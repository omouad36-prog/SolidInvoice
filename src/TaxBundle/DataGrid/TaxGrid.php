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

namespace SolidInvoice\TaxBundle\DataGrid;

use Override;
use SolidInvoice\DataGridBundle\Attributes\AsDataGrid;
use SolidInvoice\DataGridBundle\Grid;
use SolidInvoice\DataGridBundle\GridBuilder\Action\EditAction;
use SolidInvoice\DataGridBundle\GridBuilder\Batch\BatchAction;
use SolidInvoice\DataGridBundle\GridBuilder\Column\Column;
use SolidInvoice\DataGridBundle\GridBuilder\Column\DateTimeColumn;
use SolidInvoice\DataGridBundle\GridBuilder\Column\StringColumn;
use SolidInvoice\DataGridBundle\GridBuilder\Filter\ChoiceFilter;
use SolidInvoice\TaxBundle\Entity\Tax;
use SolidInvoice\TaxBundle\Enum\TaxCategory;
use SolidInvoice\TaxBundle\Repository\TaxRepository;
use Symfony\Contracts\Translation\TranslatorInterface;

#[AsDataGrid(name: 'tax_grid', title: 'Tax Rates')]
final class TaxGrid extends Grid
{
    public function __construct(private readonly TranslatorInterface $translator)
    {
    }

    public function entityFQCN(): string
    {
        return Tax::class;
    }

    /**
     * @return Column[]
     */
    #[Override]
    public function columns(): array
    {
        return [
            StringColumn::new('name'),
            StringColumn::new('rate')
                ->formatValue(static fn (string | float $value) => (string) $value . '%'),
            StringColumn::new('type')->formatValue(fn (mixed $value): string => $this->translator->trans((string) $value)),
            StringColumn::new('category')
                ->formatValue(fn (mixed $value): string => $this->translator->trans($value instanceof TaxCategory ? $value->getLabel() : (string) $value))
                ->filter(ChoiceFilter::new('category', array_column(array_map(fn (TaxCategory $c) => [$c->value, $this->translator->trans($c->getLabel())], TaxCategory::cases()), 1, 0))->multiple()),
            DateTimeColumn::new('created')
                ->format('d F Y'),
        ];
    }

    #[Override]
    public function batchActions(): iterable
    {
        return [
            BatchAction::new('Delete')
                ->icon('trash')
                ->color('danger')
                ->confirmMessage(<<<MSG
Are you sure you want to delete the selected tax rates?\n
Note, deleting a tax rate will remove it from all invoices and quotes that are using it and affect the totals.
MSG)
                ->action(static function (TaxRepository $repository, array $selectedItems): void {
                    $repository->deleteTaxRates($selectedItems);
                }),
        ];
    }

    /**
     * @return EditAction[]
     */
    #[Override]
    public function actions(): array
    {
        return [
            EditAction::new('_tax_rates_edit', ['id' => 'id']),
        ];
    }

    public function getCreateRoute(): ?string
    {
        return '_tax_rates_add';
    }
}
