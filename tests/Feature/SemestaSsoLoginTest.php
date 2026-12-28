<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\CreatesUserSchema;
use Tests\TestCase;

class SemestaSsoLoginTest extends TestCase
{
    use CreatesUserSchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createUserSchema();
        config(['services.semesta.sso_userinfo_url' => 'http://semesta.test/api/sso/v1/userinfo']);
    }

    private function userinfo(array $overrides = []): array
    {
        return array_merge([
            'sub' => '42', 'name' => 'Budi Santoso', 'username' => 'budi', 'nip' => '198701012010011001',
            'email' => 'budi@oganilirkab.go.id', 'email_verified' => true,
        ], $overrides);
    }

    public function test_token_is_verified_with_semesta_and_new_user_is_created(): void
    {
        Http::fake(['http://semesta.test/api/sso/v1/userinfo' => Http::response($this->userinfo())]);

        $this->postJson('/api/login/semesta-sso', ['access_token' => 'tok-123'])
            ->assertOk()->assertJsonPath('status', 'success')
            ->assertJsonPath('data.user.username', '198701012010011001')
            ->assertJsonPath('data.user.email', 'budi@oganilirkab.go.id')
            ->assertJsonPath('data.user.semestaIntegrated', true)
            ->assertJsonPath('data.user.access', true)
            ->assertJsonStructure(['data' => ['token']]);

        Http::assertSent(fn (HttpRequest $r) => $r->url() === 'http://semesta.test/api/sso/v1/userinfo'
            && $r->hasHeader('Authorization', 'Bearer tok-123'));
        $this->assertSame('sso:42', User::first()->perangkat_daerah_id);
    }

    public function test_existing_user_is_matched_without_overwriting_password_or_semesta_id(): void
    {
        $user = User::create([
            'fullname' => 'Budi', 'firstname' => 'Budi', 'lastname' => '', 'username' => '198701012010011001',
            'email' => 'lama@example.test', 'password' => bcrypt('lokal-pass'), 'photo' => 'storage/images/default.png',
            'access' => 'true', 'isAdmin' => 'false', 'perangkat_daerah_id' => '777',
        ]);
        Http::fake(['*' => Http::response($this->userinfo())]);

        $this->postJson('/api/login/semesta-sso', ['access_token' => 'tok'])
            ->assertOk()->assertJsonPath('data.user.id', $user->id);

        $this->assertSame(1, User::withTrashed()->count());
        $fresh = $user->fresh();
        $this->assertTrue(password_verify('lokal-pass', $fresh->password));
        $this->assertSame('777', $fresh->perangkat_daerah_id);
    }

    public function test_deleted_account_without_access_is_refused(): void
    {
        $user = User::create([
            'fullname' => 'Budi', 'firstname' => 'Budi', 'lastname' => '', 'username' => 'budi',
            'email' => 'x@example.test', 'password' => bcrypt('x'), 'photo' => 'storage/images/default.png',
            'access' => 'false', 'isAdmin' => 'false',
        ]);
        $user->delete();
        Http::fake(['*' => Http::response($this->userinfo(['nip' => null]))]);

        $this->postJson('/api/login/semesta-sso', ['access_token' => 'tok'])
            ->assertJsonPath('code', 'ACCOUNT_DELETED')->assertJsonMissingPath('data.token');
        $this->assertTrue($user->fresh()->trashed());
    }

    public function test_invalid_token_and_provider_failures(): void
    {
        Http::fakeSequence()
            ->push(['message' => 'Unauthenticated.'], 401)
            ->push([], 500)
            ->push(['sub' => '1'], 200);

        $this->postJson('/api/login/semesta-sso', ['access_token' => 'bad'])
            ->assertStatus(401)->assertJsonPath('code', 'INVALID_CREDENTIALS');
        $this->postJson('/api/login/semesta-sso', ['access_token' => 'tok'])
            ->assertStatus(503)->assertJsonPath('code', 'PROVIDER_UNAVAILABLE');
        $this->postJson('/api/login/semesta-sso', ['access_token' => 'tok'])
            ->assertStatus(502)->assertJsonPath('code', 'PROVIDER_INVALID_RESPONSE');
        $this->postJson('/api/login/semesta-sso', [])
            ->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');

        $this->assertSame(0, User::count());
    }
}
