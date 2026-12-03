<?php

namespace Tests\Feature;

use App\Models\User;
use Tests\TestCase;

class UserFactoryTest extends TestCase
{
    public function test_factory_supplies_required_user_fields(): void
    {
        $user = User::factory()->make([
            'first_name' => 'Test',
            'last_name' => 'User',
        ]);

        $this->assertSame('Test User', $user->name);
        $this->assertMatchesRegularExpression('/^09[0-9]{9}$/', $user->contact_number);
        $this->assertNotEmpty($user->username);
        $this->assertNotSame($user->username, User::factory()->make()->username);
    }
}
