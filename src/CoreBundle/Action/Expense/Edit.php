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

namespace SolidInvoice\CoreBundle\Action\Expense;

use SolidInvoice\CoreBundle\Entity\Expense;
use SolidInvoice\CoreBundle\Form\Type\ExpenseType;
use SolidInvoice\CoreBundle\Repository\ExpenseRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class Edit extends AbstractController
{
    public function __construct(
        private readonly ExpenseRepository $expenseRepository,
    ) {
    }

    public function __invoke(Request $request, Expense $expense): Response
    {
        $form = $this->createForm(ExpenseType::class, $expense);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->expenseRepository->save($expense);
            $this->addFlash('success', 'expense.flash.updated');

            return $this->redirectToRoute('_expenses_index');
        }

        return $this->render('@SolidInvoiceCore/Expense/form.html.twig', [
            'form' => $form,
            'is_edit' => true,
            'expense' => $expense,
        ]);
    }
}
