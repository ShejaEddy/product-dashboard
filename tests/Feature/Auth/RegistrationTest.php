<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_setup_and_password_recovery_are_interactive_and_single_owner(): void
    {
        $this->artisan('dashboard:owner')
            ->expectsQuestion('Owner name', 'Product Owner')
            ->expectsQuestion('Owner email', 'owner@example.test')
            ->expectsQuestion('Password (at least 12 characters)', 'owner-passphrase-test')
            ->assertSuccessful();
        $this->assertDatabaseCount('users', 1);
        $this->assertTrue(password_verify('owner-passphrase-test', User::first()->password));
        $this->artisan('dashboard:owner --reset-password')
            ->expectsQuestion('Password (at least 12 characters)', 'changed-passphrase-test')
            ->assertSuccessful();
        $this->assertDatabaseCount('users', 1);
        $this->assertTrue(password_verify('changed-passphrase-test', User::first()->password));
    }
}
