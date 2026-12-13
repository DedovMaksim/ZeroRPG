<?php

namespace Tests\Feature\Auth;

use App\Models\Base;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Volt\Volt;
use RuntimeException;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_screen_can_be_rendered(): void
    {
        $response = $this->get('/register');

        $response
            ->assertOk()
            ->assertSeeVolt('pages.auth.register');
    }

    public function test_new_users_can_register(): void
    {
        $component = Volt::test('pages.auth.register')
            ->set('name', 'Test User')
            ->set('email', 'test@example.com')
            ->set('password', 'password')
            ->set('password_confirmation', 'password');

        $component->call('register');

        $component->assertRedirect(route('dashboard', absolute: false));

        $this->assertAuthenticated();
    }

    public function test_failed_base_creation_rolls_back_registration(): void
    {
        Base::creating(static function (): never {
            throw new RuntimeException('Base initialization failed.');
        });

        $this->withoutExceptionHandling();

        try {
            Volt::test('pages.auth.register')
                ->set('name', 'Rollback Test')
                ->set('email', 'rollback@example.test')
                ->set('password', 'password')
                ->set('password_confirmation', 'password')
                ->call('register');
            $this->fail('Base initialization should have failed.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Base initialization failed.', $exception->getMessage());
        }

        $this->assertDatabaseMissing('users', ['email' => 'rollback@example.test']);
        $this->assertDatabaseCount('robots', 0);
        $this->assertDatabaseCount('bases', 0);
        $this->assertGuest();
    }
}
