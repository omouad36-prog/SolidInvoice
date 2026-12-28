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

namespace SolidInvoice\PaymentBundle\Email;

use SolidInvoice\PaymentBundle\Entity\Payment;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;

final class PaymentReceiptEmail extends TemplatedEmail
{
    public function __construct(
        private readonly Payment $payment,
    ) {
        parent::__construct();

        $this->htmlTemplate('@SolidInvoicePayment/Email/payment_receipt.html.twig');
        $this->textTemplate('@SolidInvoicePayment/Email/payment_receipt.txt.twig');
        $this->context([
            'payment' => $this->payment,
            'invoice' => $this->payment->getInvoice(),
        ]);
    }

    public function getPayment(): Payment
    {
        return $this->payment;
    }
}
