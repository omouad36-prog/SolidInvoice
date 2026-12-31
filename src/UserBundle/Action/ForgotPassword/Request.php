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

namespace SolidInvoice\UserBundle\Action\ForgotPassword;

use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use SolidInvoice\MailerBundle\Service\CentralizedEmailPolicy;
use SolidInvoice\UserBundle\Email\ResetPasswordEmail;
use SolidInvoice\UserBundle\Entity\User;
use SolidInvoice\UserBundle\Security\SignupOrigin;
use SolidInvoice\UserBundle\Repository\UserSettingRepository;
use SolidInvoice\UserBundle\Enum\UserSettingType;
use SolidInvoice\UserBundle\Form\Type\ResetPasswordRequestFormType;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request as SfRequest;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use SymfonyCasts\Bundle\ResetPassword\Controller\ResetPasswordControllerTrait;
use SymfonyCasts\Bundle\ResetPassword\Exception\ResetPasswordExceptionInterface;
use SymfonyCasts\Bundle\ResetPassword\ResetPasswordHelperInterface;

final class Request extends AbstractController
{
    use ResetPasswordControllerTrait;

    public function __construct(
        private readonly ResetPasswordHelperInterface $resetPasswordHelper,
        private readonly EntityManagerInterface $entityManager,
        private readonly MailerInterface $mailer,
        private readonly LoggerInterface $logger,
        private readonly SignupOrigin $origin,
        private readonly TranslatorInterface $translator,
        private readonly UserSettingRepository $settings,
        private readonly ?CentralizedEmailPolicy $centralizedEmailPolicy = null,
    ) {
    }

    /**
     * Display & process form to request a password reset.
     */
    public function __invoke(SfRequest $request): Response
    {
        $form = $this->createForm(ResetPasswordRequestFormType::class);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            /** @var string $email */
            $email = $form->get('email')->getData();

            return $this->processSendingPasswordResetEmail($email, $request->getLocale());
        }

        return $this->render('@SolidInvoiceUser/ForgotPassword/request.html.twig', [
            'form' => $form,
        ]);
    }

    private function processSendingPasswordResetEmail(string $emailFormData, string $requestLocale): RedirectResponse
    {
        $user = $this->entityManager->getRepository(User::class)->findOneBy([
            'email' => $emailFormData,
        ]);

        // Do not reveal whether a user account was found or not.
        if (! $user instanceof User) {
            return $this->redirectToRoute('_user_forgot_password_check_email');
        }

        if ($this->centralizedEmailPolicy !== null && ! $this->centralizedEmailPolicy->isReadyToSend()) {
            $this->logger->warning('Password reset email skipped because centralized email transport is not ready.', [
                'reason' => $this->centralizedEmailPolicy->getBlockingReasonKey(),
            ]);

            return $this->redirectToRoute('_user_forgot_password_check_email');
        }

        $base = $this->origin->canonical();
        if ($base === null) {
            return $this->redirectToRoute('_user_forgot_password_check_email');
        }

        try {
            $resetToken = $this->resetPasswordHelper->generateResetToken($user);
        } catch (ResetPasswordExceptionInterface $e) {
            return $this->redirectToRoute('_user_forgot_password_check_email');
        }

        try {
            $locale = $this->settings->getSetting($user, UserSettingType::Locale)?->getValue();
            $locale = in_array($locale, ['fr', 'en'], true) ? $locale : null;
            $linkLocale = $locale ?? ($requestLocale === 'en' ? 'en' : 'fr');
            $email = new ResetPasswordEmail($user, $resetToken, $base . '/forgot-password/recover?lang=' . $linkLocale . '#' . rawurlencode($resetToken->getToken()));
            $email->subject($this->translator->trans('reset_password.mail_subject', [], 'email', $locale));
            if ($locale !== null) {
                $email->locale($locale);
            }
            $this->mailer->send($email);
        } catch (TransportExceptionInterface $e) {
            $redactedError = str_replace($resetToken->getToken(), '[REDACTED]', $e->getMessage());
            $safeError = $this->centralizedEmailPolicy?->sanitizeError($redactedError) ?? 'Transport error';
            $this->logger->error('Failed to send password reset email: ' . $safeError);

            // Do not reveal transport failures to the user to prevent account enumeration
            return $this->redirectToRoute('_user_forgot_password_check_email');
        }

        // Store the token object in session for retrieval in check-email route.
        $this->setTokenObjectInSession($resetToken);

        return $this->redirectToRoute('_user_forgot_password_check_email');
    }
}
