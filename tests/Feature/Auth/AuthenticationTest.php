<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_login_logout_and_closed_registration(): void
    {
        $this->get('/setup')->assertOk()->assertSee('dashboard:owner');
        $this->get('/login')->assertOk()->assertDontSee('Sign up');
        $this->get('/dashboard')->assertRedirect('/login');
        $this->get('/register')->assertNotFound();
        $this->post('/register', ['name' => 'Intruder', 'email' => 'intruder@example.test', 'password' => 'long-test-password'])->assertNotFound();
        $this->assertDatabaseCount('users', 0);
        $owner = User::factory()->create();
        $this->get('/setup')->assertRedirect('/login');
        $this->post('/login', ['email' => $owner->email, 'password' => 'incorrect'])->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->post('/login', ['email' => $owner->email, 'password' => 'password'])->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($owner);
        $this->post('/logout')->assertRedirect('/');
        $this->assertGuest();
        $this->artisan('dashboard:owner')->assertFailed();
        $this->assertDatabaseCount('users', 1);
    }
}
