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
use SolidInvoice\CoreBundle\Repository\ExpenseRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;

final class Delete extends AbstractController
{
    public function __construct(
        private readonly ExpenseRepository $expenseRepository,
    ) {
    }

    public function __invoke(Request $request, Expense $expense): RedirectResponse
    {
        if ($this->isCsrfTokenValid('delete_expense_' . $expense->getId(), (string) $request->request->get('_token'))) {
            $this->expenseRepository->delete($expense);
            $this->addFlash('success', 'expense.flash.deleted');
        }

        return $this->redirectToRoute('_expenses_index');
    }
}
