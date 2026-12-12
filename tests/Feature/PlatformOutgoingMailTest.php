<?php

namespace Tests\Feature;

use App\Models\PlatformMailSetting;
use App\Models\User;
use App\Services\PlatformOutgoingMail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class PlatformOutgoingMailTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/platform/outgoing-mail';
    private const DATA = ['host' => 'smtp.gmail.com', 'port' => 465, 'sender_name' => 'GirCampus',
        'email' => 'central@example.test', 'username' => 'central@example.test', 'app_password' => 'test-secret'];

    private function signIn(string $role): void
    {
        $user = User::create(['name' => 'Operador', 'email' => 'operador@example.test', 'role' => $role,
            'password' => 'Password!123', 'status' => User::STATUS_ACTIVE]);
        $this->withToken($user->createToken('test')->plainTextToken);
    }

    public function test_only_superadmin_can_read_and_change_platform_mail(): void
    {
        $this->getJson(self::platformUrl(self::URL))->assertUnauthorized();
        $this->signIn('rector');
        $this->getJson(self::platformUrl(self::URL))->assertForbidden();
        $this->putJson(self::platformUrl(self::URL), self::DATA)->assertForbidden();
        $this->getJson(self::publicUrl('/api/platform/outgoing-mail'))->assertNotFound();
        $this->assertFalse(PlatformMailSetting::query()->exists());
    }

    public function test_verified_credentials_are_private_and_a_failed_replacement_preserves_them(): void
    {
        $this->signIn('superadmin');
        $service = $this->partialMock(PlatformOutgoingMail::class);
        $service->shouldReceive('verify')->once();
        $this->putJson(self::platformUrl(self::URL), self::DATA)->assertOk()
            ->assertJsonPath('conexion.email', 'central@example.test')->assertJsonMissingPath('conexion.app_password');
        $this->getJson(self::platformUrl(self::URL))->assertOk()->assertDontSee('test-secret');
        $this->assertNotSame('test-secret', DB::table('platform_outgoing_mail')->value('app_password'));
        $this->assertTrue($service->canDeliver());

        $service->shouldReceive('verify')->once()->andThrow(new \RuntimeException('sensitive smtp dialogue'));
        $this->putJson(self::platformUrl(self::URL), array_replace(self::DATA, ['app_password' => 'wrong']))->assertUnprocessable()
            ->assertDontSee('sensitive smtp dialogue');
        $this->assertSame('test-secret', $service->settings()->app_password);
        $same = self::DATA;
        unset($same['app_password']);
        $service->shouldReceive('verify')->once();
        $this->putJson(self::platformUrl(self::URL), array_replace($same, ['sender_name' => 'GirGit']))->assertOk();
        $this->putJson(self::platformUrl(self::URL), array_replace($same, ['username' => 'otro@example.test']))
            ->assertUnprocessable()->assertJsonValidationErrors('app_password');
        $this->putJson(self::platformUrl(self::URL), array_replace(self::DATA, ['host' => 'otro.example', 'port' => 25]))
            ->assertUnprocessable()->assertJsonValidationErrors(['host', 'port']);
    }
}
