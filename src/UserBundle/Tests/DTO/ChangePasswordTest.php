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

namespace SolidInvoice\UserBundle\Tests\DTO;

use SolidInvoice\CoreBundle\Test\Traits\FakerTestTrait;
use SolidInvoice\UserBundle\DTO\ChangePassword;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class ChangePasswordTest extends KernelTestCase
{
    use FakerTestTrait;

    private ValidatorInterface $validator;

    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();
        self::getContainer()->get('translator')->setLocale('en');
        $this->validator = self::getContainer()->get(ValidatorInterface::class);
    }

    public function testValidPasswordChange(): void
    {
        $dto = new ChangePassword();
        $dto->plainPassword = 'NewSecureP@ssw0rd2024!';

        // Validate only the plainPassword field to avoid UserPassword constraint
        $violations = $this->validator->validateProperty($dto, 'plainPassword');

        // Should pass the explicit policy; the breach check is disabled in test config.
        self::assertCount(0, $violations);
    }

    public function testPasswordTooShort(): void
    {
        $dto = new ChangePassword();
        $dto->plainPassword = 'Short1!';

        $violations = $this->validator->validateProperty($dto, 'plainPassword');

        $passwordViolations = [];
        foreach ($violations as $violation) {
            $passwordViolations[] = $violation->getMessage();
        }

        self::assertContains('Your password must be at least 12 characters long', $passwordViolations);
    }

    public function testPasswordCannotRepeatSingleCharacter(): void
    {
        $dto = new ChangePassword();
        $dto->plainPassword = 'aaaaaaaaaaaa';

        $violations = $this->validator->validateProperty($dto, 'plainPassword');

        $passwordViolations = [];
        foreach ($violations as $violation) {
            $passwordViolations[] = $violation->getMessage();
        }

        self::assertContains('A password cannot consist of a single repeated character.', $passwordViolations);
    }

    public function testPasswordCannotBeBlank(): void
    {
        $dto = new ChangePassword();
        $dto->plainPassword = '';

        $violations = $this->validator->validateProperty($dto, 'plainPassword');

        $hasBlankError = false;
        foreach ($violations as $violation) {
            if (str_contains((string) $violation->getMessage(), 'Please enter a password')) {
                $hasBlankError = true;
                break;
            }
        }

        self::assertTrue($hasBlankError);
    }

    public function testFrenchPasswordValidationMessage(): void
    {
        self::getContainer()->get('translator')->setLocale('fr');
        $dto = new ChangePassword();
        $dto->plainPassword = '';
        $messages = [];
        foreach ($this->validator->validateProperty($dto, 'plainPassword') as $violation) {
            $messages[] = $violation->getMessage();
        }
        self::assertContains('Veuillez saisir un mot de passe', $messages);
    }

    public function testCurrentPasswordCannotBeBlank(): void
    {
        $dto = new ChangePassword();
        $dto->currentPassword = '';

        $violations = $this->validator->validateProperty($dto, 'currentPassword');

        self::assertGreaterThan(0, $violations->count());
    }

    public function testPasswordLengthMaximum(): void
    {
        $dto = new ChangePassword();
        // Create a password longer than 4096 characters
        $dto->plainPassword = str_repeat('a', 4097);

        $violations = $this->validator->validateProperty($dto, 'plainPassword');

        self::assertGreaterThan(0, $violations->count());
    }

    public function testPasswordMeetsAllRequirements(): void
    {
        $dto = new ChangePassword();
        $dto->plainPassword = 'SecureP@ssw0rd2024!';

        $violations = $this->validator->validateProperty($dto, 'plainPassword');

        // Should pass the explicit policy; the breach check is disabled in test config.
        self::assertCount(0, $violations);
    }

    public function testExactlyTwelveCharacterPassphraseIsAccepted(): void
    {
        $dto = new ChangePassword();
        $dto->plainPassword = 'twelve words';

        self::assertCount(0, $this->validator->validateProperty($dto, 'plainPassword'));
    }

    public function testBreachCheckIsRetainedForAuthenticatedPasswordChanges(): void
    {
        $constraints = $this->validator->getMetadataFor(ChangePassword::class)->getPropertyMetadata('plainPassword')[0]->getConstraints();
        self::assertNotEmpty(array_filter($constraints, static fn ($constraint): bool => $constraint instanceof \Symfony\Component\Validator\Constraints\NotCompromisedPassword));
    }
}
