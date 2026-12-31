<?php

declare(strict_types=1);

namespace SolidInvoice\SettingsBundle\Action;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use SolidInvoice\CoreBundle\Company\CompanySelector;
use SolidInvoice\CoreBundle\Entity\Company;
use SolidInvoice\SettingsBundle\Entity\Setting;
use SolidInvoice\SettingsBundle\SystemConfig;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Ulid;

final class Automation extends AbstractController
{
    public function __construct(
        private readonly CompanySelector $selector,
        private readonly EntityManagerInterface $em,
        private readonly SystemConfig $settings,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        $id = $this->selector->getCompany();
        $company = $id instanceof Ulid ? $this->em->find(Company::class, $id) : null;
        if (! $company instanceof Company || $this->getUser() === null) {
            throw $this->createAccessDeniedException();
        }
        if ($request->isMethod('POST')) {
            if (! $this->isCsrfTokenValid('company_automation_' . $id, $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException();
            }
            $locale = $request->request->getString('email_locale');
            if (! in_array($locale, ['fr', 'en'], true)) {
                throw new \Symfony\Component\HttpKernel\Exception\BadRequestHttpException('Unsupported locale.');
            }
            // Existing accounts have no rows until explicitly opted in.
            $this->em->wrapInTransaction(function () use ($company, $request, $locale): void {
                $this->em->lock($company, LockMode::PESSIMISTIC_WRITE);
                $this->em->refresh($company);
                foreach ([
                    'automatic_invoice' => $request->request->getString('automatic_invoice') === '1' ? '1' : '0',
                    'automatic_receipt' => $request->request->getString('automatic_receipt') === '1' ? '1' : '0',
                    'email_locale' => $locale,
                ] as $suffix => $value) {
                    $key = 'system/automation/' . $suffix;
                    $setting = $this->em->getRepository(Setting::class)->findOneBy(['company' => $company, 'key' => $key]);
                    if (! $setting instanceof Setting) {
                        $setting = (new Setting())->setKey($key);
                        $setting->setCompany($company);
                        $setting->setType($suffix === 'email_locale' ? ChoiceType::class : CheckboxType::class);
                        $setting->setDefaultValue($suffix === 'email_locale' ? 'fr' : '0');
                        $this->em->persist($setting);
                    }
                    $setting->setValue($value);
                }
            });
            $this->addFlash('success', 'settings.saved.success');
            return $this->redirectToRoute('_settings_automation');
        }

        return $this->render('@SolidInvoiceSettings/Settings/automation.html.twig', [
            'token_id' => 'company_automation_' . $id,
            'automatic_invoice' => $this->settings->get('system/automation/automatic_invoice') === '1',
            'automatic_receipt' => $this->settings->get('system/automation/automatic_receipt') === '1',
            'email_locale' => $this->settings->get('system/automation/email_locale') === 'en' ? 'en' : 'fr',
        ]);
    }
}
