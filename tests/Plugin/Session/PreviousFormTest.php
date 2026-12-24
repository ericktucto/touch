<?php

namespace Touch\Tests\Plugin\Session;

use Mezzio\Flash\FlashMessages;
use Mezzio\Flash\FlashMessagesInterface;
use Mezzio\Session\Session;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Touch\Plugin\Session\PreviousForm;

class PreviousFormTest extends TestCase
{
    private const array ERRORS = ['name' => ['Name is required'], 'address.city' => ['City is required']];

    private function previous(): PreviousForm
    {
        $session = new Session([]);
        (new PreviousForm(FlashMessages::createFromSession($session)))->remember(self::ERRORS, [
            'name' => '',
            'address' => ['city' => 'Lima'],
            'colors' => ['red', 'blue'],
        ]);

        return new PreviousForm(FlashMessages::createFromSession($session));
    }

    #[Test]
    public function old_gives_the_values_that_were_sent(): void
    {
        $form = $this->previous();

        $this->assertSame('', $form->old('name', 'default'));
        $this->assertSame('Lima', $form->old('address.city'));
        $this->assertSame(['city' => 'Lima'], $form->old('address'));
        $this->assertSame(['red', 'blue'], $form->old('colors'));
        $this->assertSame('blue', $form->old('colors.1'));
        $this->assertNull($form->old('age'));
        $this->assertSame('default', $form->old('address.zip', 'default'));
        $this->assertSame('default', $form->old('name.first', 'default'));
    }

    #[Test]
    public function errors_gives_all_of_them_or_the_ones_of_a_field(): void
    {
        $form = $this->previous();

        $this->assertSame(self::ERRORS, $form->errors());
        $this->assertSame(['City is required'], $form->errors('address.city'));
        $this->assertSame([], $form->errors('age'));
    }

    #[Test]
    public function is_empty_without_a_previous_form(): void
    {
        $form = new PreviousForm(FlashMessages::createFromSession(new Session([])));

        $this->assertSame([], $form->errors());
        $this->assertSame([], $form->errors('name'));
        $this->assertSame('default', $form->old('name', 'default'));
    }

    #[Test]
    public function reads_the_flash_only_once_and_when_asked(): void
    {
        $flash = $this->createMock(FlashMessagesInterface::class);
        $flash->expects($this->never())->method($this->anything());
        new PreviousForm($flash);

        $flash = $this->createMock(FlashMessagesInterface::class);
        $flash->expects($this->once())->method('getFlash')->willReturn(null);
        $form = new PreviousForm($flash);
        $form->old('name');
        $form->errors();
        $form->old('email');
    }
}
