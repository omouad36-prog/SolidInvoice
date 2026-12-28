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

namespace SolidInvoice\UserBundle\Action;

use Doctrine\ORM\EntityManagerInterface;
use SolidInvoice\CoreBundle\Locale\SupportedLocales;
use SolidInvoice\UserBundle\Entity\User;
use SolidInvoice\UserBundle\Enum\UserSettingType;
use SolidInvoice\UserBundle\Form\Type\ProfileType;
use SolidInvoice\UserBundle\Repository\UserRepositoryInterface;
use SolidInvoice\UserBundle\Repository\UserSettingRepository;
use Symfony\Bridge\Twig\Attribute\Template;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use function assert;

final readonly class EditProfile
{
    public function __construct(
        private FormFactoryInterface $formFactory,
        private UserRepositoryInterface $userRepository,
        private TokenStorageInterface $tokenStorage,
        private RouterInterface $router,
        private UserSettingRepository $userSettingRepository,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @return array{form: FormView}|Response
     */
    #[Template('@SolidInvoiceUser/Profile/edit.html.twig')]
    public function __invoke(Request $request): array | Response
    {
        $user = $this->tokenStorage->getToken()?->getUser();
        if (! $user instanceof User) {
            throw new AccessDeniedException('User must be authenticated to edit profile.');
        }

        $localeSetting = $this->userSettingRepository->findOneBy([
            'user' => $user,
            'key' => UserSettingType::Locale,
        ]);
        $currentPreferredLocale = SupportedLocales::normalize($localeSetting?->getValue() ?? $request->getLocale());

        $form = $this->formFactory->create(ProfileType::class, $user, [
            'preferred_locale' => $currentPreferredLocale,
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $selectedLocale = SupportedLocales::normalize((string) $form->get('preferred_locale')->getData());
            $this->userSettingRepository->saveSetting($user, UserSettingType::Locale, $selectedLocale);
            $this->userRepository->save($user);
            $this->entityManager->flush();

            $session = $request->getSession();
            assert($session instanceof Session);
            $session->set('_locale', $selectedLocale);
            $session->getFlashBag()->add('success', 'profile.edit.success');

            return new RedirectResponse($this->router->generate('_profile'));
        }

        return [
            'form' => $form->createView(),
        ];
    }
}
