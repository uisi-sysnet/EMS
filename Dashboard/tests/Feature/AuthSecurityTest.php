<?php

namespace Tests\Feature;

use App\Http\Controllers\EnvEditorController;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AuthSecurityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // The real migrations are PostgreSQL-only; this test needs just the users table.
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('contact_number')->nullable();
            $t->string('email')->unique();
            $t->string('username')->unique();
            $t->timestamp('email_verified_at')->nullable();
            $t->string('password');
            $t->string('role')->default('user');
            $t->rememberToken();
            $t->timestamps();
        });
    }

    public function test_old_hardcoded_logins_are_rejected(): void
    {
        foreach (['superAdmin', 'admin', 'user'] as $name) {
            $this->post('/login', ['username' => $name, 'password' => $name])
                ->assertSessionHasErrors('username');
            $this->assertNull(session('authenticated'));
        }
    }

    public function test_database_user_can_log_in(): void
    {
        User::create(['email' => 'a@x', 'username' => 'alice', 'password' => Hash::make('secret123'), 'role' => 'admin']);

        $this->post('/login', ['username' => 'alice', 'password' => 'secret123'])->assertRedirect('/');
        $this->assertSame('admin', session('role'));
    }

    public function test_registration_is_gone(): void
    {
        $this->get('/register')->assertNotFound();
    }

    public function test_login_is_throttled(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', ['username' => 'nobody', 'password' => 'wrong']);
        }
        $this->post('/login', ['username' => 'nobody', 'password' => 'wrong'])->assertStatus(429);
    }

    public function test_env_editor_drops_keys_outside_its_prefixes(): void
    {
        $filter = (new \ReflectionMethod(EnvEditorController::class, 'onlyKeys'))->getClosure(new EnvEditorController);

        $out = $filter("AQ_DB_HOST=db\nTERMINAL_SHARED_SECRET=x\nAQ_DB_PASS=a\rTERMINAL_SHARED_SECRET=y\n# note", ['AQ_DB_']);

        $this->assertSame("AQ_DB_HOST=db\nAQ_DB_PASS=aTERMINAL_SHARED_SECRET=y\n# note", $out);
        $this->assertStringNotContainsString("\nTERMINAL", $out);
    }
}
