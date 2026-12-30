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

namespace SolidInvoice\CoreBundle\Tests\Form\Type;

use Brick\Math\BigDecimal;
use Generator;
use Mockery as M;
use Money\Currency;
use Override;
use SolidInvoice\CoreBundle\Entity\Discount;
use SolidInvoice\CoreBundle\Form\Type\DiscountType;
use SolidInvoice\CoreBundle\Tests\FormTestCase;
use SolidInvoice\SettingsBundle\SystemConfig;
use Symfony\Component\Form\FormExtensionInterface;
use Symfony\Component\Form\PreloadedExtension;

final class DiscountTypeTest extends FormTestCase
{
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

        return [
            new PreloadedExtension([new DiscountType($systemConfig)], []),
        ];
    }

    public function testSubmit(): void
    {
        foreach ($this->discountProvider() as $discountItem) {
            $formData = [
                'type' => $discountItem[0],
                'value' => $discountItem[1],
            ];

            $object = new Discount();
            $object->setType($discountItem[0]);
            $object->setValue(BigDecimal::of($discountItem[1])->multipliedBy(100));

            $this->assertFormData(DiscountType::class, $formData, $object);
        }
    }

    public function testCanadianPilotPercentageFormKeepsBasisPointUnit(): void
    {
        $form = $this->factory->create(DiscountType::class, new Discount(), ['currency' => new Currency('CAD')]);
        $form->submit(['type' => Discount::TYPE_PERCENTAGE, 'value' => '1']);
        self::assertTrue($form->isSynchronized());
        $discount = $form->getData();
        self::assertInstanceOf(Discount::class, $discount);
        self::assertTrue($discount->isPercentageInBasisPoints());
        self::assertSame(100.0, $discount->getValuePercentage());

        $canonical = (new Discount())->setType(Discount::TYPE_PERCENTAGE)->setValue(10);
        $form = $this->factory->create(DiscountType::class, $canonical, ['currency' => new Currency('CAD')]);
        self::assertEquals('10', $form->createView()->children['value']->vars['value']);
    }

    public function discountProvider(): Generator
    {
        yield [Discount::TYPE_PERCENTAGE, $this->faker->numberBetween(0, 100)];
        yield [Discount::TYPE_MONEY, $this->faker->numberBetween(0, 100)];
    }
}
