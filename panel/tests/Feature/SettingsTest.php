<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_email_can_be_changed_with_current_password(): void
    {
        $user = User::factory()->create(['password' => 'correct-horse-battery']);

        $this->actingAs($user)
            ->post('/beallitasok/email', [
                'email' => 'uj-cim@example.com',
                'current_password' => 'correct-horse-battery',
            ])
            ->assertRedirect('/beallitasok')
            ->assertSessionHas('success');

        $this->assertSame('uj-cim@example.com', $user->fresh()->email);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'settings.email_changed',
            'subject' => 'uj-cim@example.com',
        ]);
    }

    public function test_email_change_requires_correct_password(): void
    {
        $user = User::factory()->create(['password' => 'correct-horse-battery']);
        $original = $user->email;

        $this->actingAs($user)
            ->from('/beallitasok')
            ->post('/beallitasok/email', [
                'email' => 'valami@example.com',
                'current_password' => 'wrong-password',
            ])
            ->assertRedirect('/beallitasok')
            ->assertSessionHasErrors('current_password', null, 'email_form');

        $this->assertSame($original, $user->fresh()->email);
    }

    public function test_email_change_rejects_invalid_and_taken_addresses(): void
    {
        $user = User::factory()->create(['password' => 'correct-horse-battery']);
        $other = User::factory()->create();
        $original = $user->email;

        $this->actingAs($user)
            ->from('/beallitasok')
            ->post('/beallitasok/email', [
                'email' => 'nem-email',
                'current_password' => 'correct-horse-battery',
            ])
            ->assertSessionHasErrors('email', null, 'email_form');

        $this->actingAs($user)
            ->from('/beallitasok')
            ->post('/beallitasok/email', [
                'email' => $other->email,
                'current_password' => 'correct-horse-battery',
            ])
            ->assertSessionHasErrors('email', null, 'email_form');

        $this->assertSame($original, $user->fresh()->email);
    }
}
