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

use SolidInvoice\CoreBundle\Action\CreateCompany;
use SolidInvoice\CoreBundle\Action\DeleteCompany;
use SolidInvoice\CoreBundle\Action\Expense\Create as CreateExpense;
use SolidInvoice\CoreBundle\Action\Expense\Delete as DeleteExpense;
use SolidInvoice\CoreBundle\Action\Expense\Edit as EditExpense;
use SolidInvoice\CoreBundle\Action\Expense\Index as ListExpenses;
use SolidInvoice\CoreBundle\Action\Platform\AccessIndex;
use SolidInvoice\CoreBundle\Action\Platform\UpdateCompanyAccess;
use SolidInvoice\CoreBundle\Action\Product\Create as CreateProduct;
use SolidInvoice\CoreBundle\Action\Product\Delete as DeleteProduct;
use SolidInvoice\CoreBundle\Action\Product\Edit as EditProduct;
use SolidInvoice\CoreBundle\Action\Product\ExportCsv as ExportProductsCsv;
use SolidInvoice\CoreBundle\Action\Product\Image as ProductImage;
use SolidInvoice\CoreBundle\Action\Product\ImportCsv as ImportProductsCsv;
use SolidInvoice\CoreBundle\Action\Product\Index as ListProducts;
use SolidInvoice\CoreBundle\Action\Report\ExportCsv as ExportReportCsv;
use SolidInvoice\CoreBundle\Action\Report\ExportPdf as ExportReportPdf;
use SolidInvoice\CoreBundle\Action\Report\ExportXlsx as ExportReportXlsx;
use SolidInvoice\CoreBundle\Action\Report\Index as FinancialReportIndex;
use SolidInvoice\CoreBundle\Action\Search;
use SolidInvoice\CoreBundle\Action\SearchSuggestions;
use SolidInvoice\CoreBundle\Action\SelectCompany;
use SolidInvoice\CoreBundle\Action\SwitchLocale;
use SolidInvoice\CoreBundle\Action\ViewBilling;
use SolidInvoice\CoreBundle\Export\Action\DownloadExport;
use SolidInvoice\CoreBundle\Export\Action\ListExports;
use SolidInvoice\CoreBundle\Export\Action\RequestExport;
use SolidInvoice\CoreBundle\Action\Storefront\Manage as ManageStorefront;
use SolidInvoice\CoreBundle\Action\Storefront\PublicPage as PublicStorefront;
use Symfony\Bundle\FrameworkBundle\Controller\RedirectController;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

return static function (RoutingConfigurator $routingConfigurator): void {
    $routingConfigurator
        ->add('_public_quote_response', '/quote-response')
        ->controller(\SolidInvoice\QuoteBundle\Action\PublicQuoteResponse::class)
        ->methods(['GET', 'POST']);

    $routingConfigurator
        ->add('_home', '/')
        ->controller([RedirectController::class, 'redirectAction'])
        ->defaults(
            [
                'route' => '_dashboard',
                'permanent' => true,
            ]
        );

    $routingConfigurator
        ->add('_view_quote_external', '/view/quote/{uuid}.{_format}')
        ->controller([ViewBilling::class, 'quoteAction'])
        ->defaults(['_format' => 'html'])
        ->requirements(['uuid' => '[a-zA-Z0-9-]{36}', '_format' => 'html|pdf']);

    $routingConfigurator
        ->add('_view_invoice_external', '/view/invoice/{uuid}.{_format}')
        ->controller([ViewBilling::class, 'invoiceAction'])
        ->defaults(['_format' => 'html'])
        ->requirements(['uuid' => '[a-zA-Z0-9-]{36}', '_format' => 'html|pdf']);

    $routingConfigurator
        ->add('_select_company', '/select-company')
        ->controller(SelectCompany::class);

    $routingConfigurator
        ->add('_switch_company', '/select-company/{id}')
        ->controller([SelectCompany::class, 'switchCompany']);

    $routingConfigurator
        ->add('_create_company', '/create-company')
        ->controller(CreateCompany::class);

    $routingConfigurator
        ->add('_delete_company', '/delete-company')
        ->controller(DeleteCompany::class)
        ->methods(['POST'])
    ;

    $routingConfigurator
        ->add('_search', '/search')
        ->controller(Search::class)
        ->methods(['GET']);

    $routingConfigurator
        ->add('_search_suggestions', '/search/suggestions')
        ->controller(SearchSuggestions::class)
        ->methods(['GET']);

    $routingConfigurator
        ->add('_export_list', '/profile/exports')
        ->controller(ListExports::class)
        ->methods(['GET']);

    $routingConfigurator
        ->add('_export_request', '/profile/exports')
        ->controller(RequestExport::class)
        ->methods(['POST']);

    $routingConfigurator
        ->add('_export_download', '/profile/exports/{id}/download')
        ->controller(DownloadExport::class)
        ->methods(['GET']);

    $routingConfigurator
        ->add('_switch_locale', '/locale/{locale}')
        ->controller(SwitchLocale::class)
        ->requirements(['locale' => 'fr|en'])
        ->methods(['GET', 'POST']);

    $routingConfigurator
        ->add('_products_index', '/products')
        ->controller(ListProducts::class)
        ->methods(['GET']);

    $routingConfigurator
        ->add('_products_add', '/products/add')
        ->controller(CreateProduct::class)
        ->methods(['GET', 'POST']);

    $routingConfigurator
        ->add('_products_export_csv', '/products/export.csv')
        ->controller(ExportProductsCsv::class)
        ->methods(['GET']);

    $routingConfigurator
        ->add('_products_import_csv', '/products/import')
        ->controller(ImportProductsCsv::class)
        ->methods(['POST']);

    $routingConfigurator
        ->add('_products_edit', '/products/edit/{id}')
        ->controller(EditProduct::class)
        ->methods(['GET', 'POST']);

    $routingConfigurator
        ->add('_products_delete', '/products/delete/{id}')
        ->controller(DeleteProduct::class)
        ->methods(['POST']);

    $routingConfigurator
        ->add('_products_image', '/products/{id}/image')
        ->controller(ProductImage::class)
        ->methods(['GET']);

    $routingConfigurator
        ->add('_expenses_index', '/expenses')
        ->controller(ListExpenses::class)
        ->methods(['GET']);

    $routingConfigurator
        ->add('_expenses_add', '/expenses/add')
        ->controller(CreateExpense::class)
        ->methods(['GET', 'POST']);

    $routingConfigurator
        ->add('_expenses_edit', '/expenses/edit/{id}')
        ->controller(EditExpense::class)
        ->methods(['GET', 'POST']);

    $routingConfigurator
        ->add('_expenses_delete', '/expenses/delete/{id}')
        ->controller(DeleteExpense::class)
        ->methods(['POST']);

    $routingConfigurator
        ->add('_reports_index', '/reports')
        ->controller(FinancialReportIndex::class)
        ->methods(['GET']);

    $routingConfigurator
        ->add('_reports_export_pdf', '/reports/export.pdf')
        ->controller(ExportReportPdf::class)
        ->methods(['GET']);

    $routingConfigurator
        ->add('_reports_export_csv', '/reports/export.csv')
        ->controller(ExportReportCsv::class)
        ->methods(['GET']);

    $routingConfigurator
        ->add('_reports_export_xlsx', '/reports/export.xlsx')
        ->controller(ExportReportXlsx::class)
        ->methods(['GET']);

    $routingConfigurator
        ->add('_shop_public', '/shop/{slug}')
        ->controller([PublicStorefront::class, 'page'])
        ->requirements(['slug' => '[a-z0-9][a-z0-9-]{1,62}[a-z0-9]'])
        ->methods(['GET', 'POST']);

    $routingConfigurator
        ->add('_shop_image', '/shop/{slug}/image/{id}')
        ->controller([PublicStorefront::class, 'image'])
        ->requirements(['slug' => '[a-z0-9][a-z0-9-]{1,62}[a-z0-9]', 'id' => '[A-Z0-9]{26}'])
        ->methods(['GET']);

    $routingConfigurator
        ->add('_storefront_settings', '/storefront')
        ->controller([ManageStorefront::class, 'settings'])
        ->methods(['GET', 'POST']);

    $routingConfigurator
        ->add('_storefront_inbox', '/storefront/requests')
        ->controller([ManageStorefront::class, 'inbox'])
        ->methods(['GET']);

    $routingConfigurator
        ->add('_storefront_update', '/storefront/requests/{id}')
        ->controller([ManageStorefront::class, 'update'])
        ->requirements(['id' => '[A-Z0-9]{26}'])
        ->methods(['POST']);

    $routingConfigurator
        ->add('_platform_access_index', '/platform/access')
        ->controller(AccessIndex::class)
        ->methods(['GET']);

    $routingConfigurator
        ->add('_platform_access_update', '/platform/access/{id}')
        ->controller(UpdateCompanyAccess::class)
        ->methods(['POST']);
};
