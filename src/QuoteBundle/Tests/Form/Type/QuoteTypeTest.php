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

namespace SolidInvoice\QuoteBundle\Tests\Form\Type;

use Brick\Math\BigDecimal;
use Doctrine\ORM\EntityManagerInterface;
use Mockery as M;
use Money\Currency;
use Override;
use SolidInvoice\ClientBundle\Test\Factory\ClientFactory;
use SolidInvoice\ClientBundle\Test\Factory\ContactFactory;
use SolidInvoice\CoreBundle\Company\CompanySelector;
use SolidInvoice\CoreBundle\Entity\Discount;
use SolidInvoice\CoreBundle\Form\Type\CustomFieldValueCollectionType;
use SolidInvoice\CoreBundle\Form\Type\DiscountType;
use SolidInvoice\CoreBundle\Generator\BillingIdGenerator;
use SolidInvoice\CoreBundle\Repository\CustomFieldRepository;
use SolidInvoice\CoreBundle\Repository\CustomFieldValueRepository;
use SolidInvoice\CoreBundle\Service\CustomField\CustomFieldTypeResolver;
use SolidInvoice\CoreBundle\Test\Factory\CompanyFactory;
use SolidInvoice\CoreBundle\Tests\FormTestCase;
use SolidInvoice\QuoteBundle\DTO\QuoteFormDTO;
use SolidInvoice\QuoteBundle\Enum\QuoteClientMode;
use SolidInvoice\QuoteBundle\Form\Type\ItemType;
use SolidInvoice\QuoteBundle\Form\Type\QuoteType;
use SolidInvoice\SettingsBundle\SystemConfig;
use SolidWorx\Platform\PlatformBundle\Feature\FeatureGate;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\FormExtensionInterface;
use Symfony\Component\Form\PreloadedExtension;
use Symfony\UX\Autocomplete\Checksum\ChecksumCalculator;
use Symfony\UX\Autocomplete\Form\AutocompleteChoiceTypeExtension;

final class QuoteTypeTest extends FormTestCase
{
    public function testSubmit(): void
    {
        $notes = $this->faker->text();
        $terms = $this->faker->text();
        $discountValue = $this->faker->numberBetween(0, 100);
        $client = ClientFactory::createOne();

        $formData = [
            'clientMode' => 'existing',
            'client' => $client->getId()
                ->toString(),
            'discount' => [
                'value' => $discountValue,
                'type' => Discount::TYPE_PERCENTAGE,
            ],
            'lines' => [],
            'quoteId' => '10',
            'notes' => $notes,
            'terms' => $terms,
            'total' => '0',
            'baseTotal' => '0',
            'tax' => '0',
            'users' => [],
        ];

        $dto = new QuoteFormDTO();
        $dto->clientMode = QuoteClientMode::Existing;
        $dto->client = $client;
        $dto->quoteId = '10';
        $dto->terms = $terms;
        $dto->notes = $notes;

        $discount = new Discount();
        $discount->setType(Discount::TYPE_PERCENTAGE);
        $discount->setValue(BigDecimal::of($discountValue)->multipliedBy(100));

        $dto->discount = $discount;
        $dto->total = '0';
        $dto->baseTotal = '0';
        $dto->tax = '0';

        $this->assertFormData($this->factory->create(QuoteType::class, new QuoteFormDTO()), $formData, $dto);
    }

    public function testSubmitWithNewClient(): void
    {
        $notes = $this->faker->text();
        $terms = $this->faker->text();
        $discountValue = $this->faker->numberBetween(0, 100);

        $formData = [
            'clientMode' => 'new',
            'newClientName' => 'New Client',
            'newContactFirstName' => 'John',
            'newContactLastName' => 'Doe',
            'newContactEmail' => 'john@example.com',
            'discount' => [
                'value' => $discountValue,
                'type' => Discount::TYPE_PERCENTAGE,
            ],
            'lines' => [],
            'quoteId' => '10',
            'notes' => $notes,
            'terms' => $terms,
            'total' => '0',
            'baseTotal' => '0',
            'tax' => '0',
        ];

        $dto = new QuoteFormDTO();
        $dto->clientMode = QuoteClientMode::NewClient;
        $dto->newClientName = 'New Client';
        $dto->newContactFirstName = 'John';
        $dto->newContactLastName = 'Doe';
        $dto->newContactEmail = 'john@example.com';
        $dto->quoteId = '10';
        $dto->terms = $terms;
        $dto->notes = $notes;

        $discount = new Discount();
        $discount->setType(Discount::TYPE_PERCENTAGE);
        $discount->setValue(BigDecimal::of($discountValue)->multipliedBy(100));

        $dto->discount = $discount;
        $dto->total = '0';
        $dto->baseTotal = '0';
        $dto->tax = '0';

        $this->assertFormData($this->factory->create(QuoteType::class, new QuoteFormDTO()), $formData, $dto);
    }

    public function testCanadianPilotQuoteRejectsForeignClientAndContact(): void
    {
        $local = ClientFactory::createOne(['company' => $this->company, 'name' => 'Local QA Client', 'currencyCode' => 'CAD']);
        $otherCompany = CompanyFactory::createOne();
        $selector = self::getContainer()->get(CompanySelector::class);
        $selector->switchCompany($otherCompany->getId());
        $foreign = ClientFactory::createOne(['company' => $otherCompany, 'name' => 'Foreign QA Client', 'currencyCode' => 'CAD']);
        $foreignContact = ContactFactory::createOne(['company' => $otherCompany, 'client' => $foreign, 'email' => 'foreign-pilot@example.com']);
        $selector->switchCompany($this->company->getId());

        $form = $this->factory->create(QuoteType::class, new QuoteFormDTO());
        $common = [
            'clientMode' => 'existing',
            'quoteId' => 'QA-CROSS-TENANT',
            'discount' => ['type' => Discount::TYPE_PERCENTAGE, 'value' => '0'],
            'lines' => [],
            'total' => '0',
            'baseTotal' => '0',
            'tax' => '0',
        ];
        $form->submit($common + ['client' => (string) $foreign->getId()]);
        self::assertFalse($form->get('client')->isSynchronized());

        $form = $this->factory->create(QuoteType::class, new QuoteFormDTO());
        $form->submit($common + [
            'client' => (string) $local->getId(),
            'users' => [(string) $foreignContact->getId()],
        ]);
        self::assertTrue($form->get('client')->isSynchronized());
        // Expanded choice fields may discard unknown IDs while remaining synchronized;
        // the server must reject the tampered request and never bind the foreign contact.
        self::assertFalse($form->isValid());
        self::assertNotContains((string) $foreignContact->getId(), $form->getData()->users->map(static fn ($contact) => (string) $contact->getId())->getValues());
    }

    /**
     * @return array<FormExtensionInterface>
     */
    #[Override]
    protected function getExtensions(): array
    {
        $systemConfig = M::mock(SystemConfig::class);

        $systemConfig
            ->shouldReceive('getCurrency')
            ->zeroOrMoreTimes()
            ->andReturn(new Currency('USD'));

        $systemConfig
            ->shouldReceive('get')
            ->zeroOrMoreTimes()
            ->andReturn('random_number');

        $featureGate = $this->createStub(FeatureGate::class);
        $featureGate->method('isEnabled')
            ->willReturn(true);

        $type = new QuoteType($systemConfig, new BillingIdGenerator(new ServiceLocator(['random_number' => static fn () => new class() {
            public function generate(): string
            {
                return '10';
            }
        }]), $systemConfig), $featureGate, self::getContainer()->get(CompanySelector::class));
        $itemType = new ItemType($this->registry);

        $customFieldsType = new CustomFieldValueCollectionType(
            M::mock(CustomFieldRepository::class, ['findByTargetOrdered' => []]),
            M::mock(CustomFieldValueRepository::class, ['findForRecord' => []]),
            new CustomFieldTypeResolver(),
            $this->createStub(EntityManagerInterface::class),
        );

        return [
            new PreloadedExtension([$type, $itemType, new DiscountType($systemConfig), $customFieldsType], [
                ChoiceType::class => [
                    new AutocompleteChoiceTypeExtension(new ChecksumCalculator($_SERVER['SOLIDINVOICE_APP_SECRET'])),
                ],
            ]),
        ];
    }
}
