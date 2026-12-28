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

namespace SolidInvoice\PaymentBundle\Action;

use Mpdf\MpdfException;
use SolidInvoice\CoreBundle\Company\CompanySelector;
use SolidInvoice\CoreBundle\Pdf\Generator;
use SolidInvoice\CoreBundle\Response\PdfResponse;
use SolidInvoice\PaymentBundle\Entity\Payment;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Uid\Ulid;
use Twig\Environment;
use function preg_replace;

final class ReceiptPdf extends AbstractController
{
    public function __construct(
        private readonly Generator $pdfGenerator,
        private readonly Environment $twig,
        private readonly CompanySelector $companySelector,
    ) {
    }

    /**
     * @throws MpdfException
     */
    public function __invoke(Payment $payment): PdfResponse
    {
        $companyId = $this->companySelector->getCompany();
        if (! $companyId instanceof Ulid || ! $payment->getCompany()->getId()->equals($companyId)) {
            throw new AccessDeniedHttpException();
        }

        if (! $this->pdfGenerator->canPrintPdf()) {
            throw new NotFoundHttpException('PDF generation is unavailable.');
        }

        $html = $this->twig->render('@SolidInvoicePayment/Pdf/receipt.html.twig', [
            'payment' => $payment,
            'invoice' => $payment->getInvoice(),
        ]);

        $invoiceId = $payment->getInvoice()?->getInvoiceId() ?? (string) $payment->getId();
        $safeId = preg_replace('/[^A-Za-z0-9_-]+/', '-', $invoiceId) ?: 'payment';

        return new PdfResponse(
            $this->pdfGenerator->generate($html),
            'receipt-' . $safeId . '.pdf',
        );
    }
}
