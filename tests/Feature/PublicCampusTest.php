<?php

namespace Tests\Feature;

use App\Mail\CampusDemoRequest;
use App\Models\User;
use App\Models\PlatformDemoRequest;
use App\Services\PlatformDemoContact;
use App\Services\PlatformOutgoingMail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class PublicCampusTest extends TestCase
{
    use RefreshDatabase;

    private const PUBLIC_FORM = '/api/publico/demo';
    private const SETTING = '/api/platform/demo-setting';
    private const INBOX = '/api/platform/solicitudes-demo';
    private const DIRECTORY = '/api/publico/colegios/buscar';
    private const DATA = [
        'nombre' => 'María Díaz', 'correo' => 'maria@example.test', 'celular' => '3001234567',
        'colegio' => 'Colegio del Norte', 'cargo' => 'Rectora', 'estudiantes' => 420,
    ];

    public function test_admin_configures_a_separate_recipient_and_the_public_form_delivers_only_there(): void
    {
        Mail::fake();
        config(['mail.default' => 'smtp']);
        $this->getJson(self::platformUrl(self::SETTING))->assertUnauthorized();
        $admin = User::create(['name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'Password!123',
            'role' => 'superadmin', 'status' => User::STATUS_ACTIVE]);
        $this->withToken($admin->createToken('test')->plainTextToken)
            ->putJson(self::platformUrl(self::SETTING), ['correo' => 'demos@example.test'])->assertOk()->assertJsonPath('correo', 'demos@example.test');
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $this->getJson(self::publicUrl('/api/platform/demo-setting'))->assertNotFound();
        $this->withHeader('Origin', self::publicUrl())->postJson(self::publicUrl(self::PUBLIC_FORM), self::DATA + ['to' => 'other@example.test'])
            ->assertOk()->assertJsonMissingPath('correo')->assertDontSee('demos@example.test');
        Mail::assertSent(CampusDemoRequest::class, 1);
        Mail::assertSent(CampusDemoRequest::class, fn ($mail) => count($mail->to) === 1
            && $mail->hasTo('demos@example.test') && $mail->solicitud['celular'] === '+573001234567'
            && str_contains($mail->render(), 'Colegio del Norte'));
        $demo = PlatformDemoRequest::sole();
        $this->assertNull($demo->reviewed_at);
        $this->flushHeaders();
        $this->withToken($admin->createToken('review')->plainTextToken)
            ->getJson(self::platformUrl(self::INBOX))->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.correo', self::DATA['correo'])->assertJsonPath('data.0.celular', '+573001234567')
            ->assertJsonPath('data.0.url_token', $demo->url_token)->assertJsonMissingPath('data.0.id');
        $review = self::platformUrl(self::INBOX).'/'.$demo->url_token.'/revisada';
        $first = $this->patchJson($review)->assertOk()->json('reviewed_at');
        $this->assertNotNull($first);
        $this->travel(5)->minutes();
        $this->patchJson($review)->assertOk()->assertJsonPath('reviewed_at', $first);
        $this->getJson(self::platformUrl(self::INBOX))->assertOk()->assertJsonPath('data.0.reviewed_at', $first);
        $this->assertSame(1, \App\Models\PlatformAuditLog::where('recurso', 'platform.demo.review')->count());
        $this->patchJson(self::platformUrl(self::INBOX).'/1/revisada')->assertNotFound();
        Mail::assertSent(CampusDemoRequest::class, 1);
    }

    public function test_directory_only_shows_authorized_schools_and_distinguishes_shared_names_by_subdomain(): void
    {
        $url = self::publicUrl(self::DIRECTORY);
        foreach (['inmaculada', 'inmaculada-sur', 'privado', 'suspendido', 'sede-norte'] as $slug) {
            DB::table('tenants')->insert(['id' => $slug, 'slug' => $slug, 'name' => 'Inmaculada',
                'tipo' => $slug === 'sede-norte' ? 'sede' : 'colegio',
                'status' => $slug === 'suspendido' ? 'suspended' : 'active']);
            DB::table('domains')->insert(['domain' => $slug, 'tenant_id' => $slug]);
        }
        $this->postJson($url, ['nombre' => 'Inmaculada'])->assertForbidden();
        $this->withHeader('Origin', self::publicUrl());
        $this->postJson($url, ['nombre' => 'in'])->assertUnprocessable();
        $this->postJson($url, ['nombre' => 'Inmaculada'])->assertExactJson(['data' => []]);
        DB::table('tenants')->where('slug', '!=', 'privado')->update(['public_directory' => true]);
        DB::table('tenants')->where('slug', 'inmaculada')->update(['departamento' => '41', 'municipio' => '41001']);
        DB::table('tenants')->where('slug', 'inmaculada-sur')->update(['departamento' => '25', 'municipio' => '25754']);
        $this->postJson($url, ['nombre' => 'MACUL'])->assertOk()->assertExactJson(['data' => [
            ['nombre' => 'Inmaculada', 'subdominio' => 'inmaculada', 'municipio' => 'Neiva', 'departamento' => 'Huila', 'referencia_publica' => null],
            ['nombre' => 'Inmaculada', 'subdominio' => 'inmaculada-sur', 'municipio' => 'Soacha', 'departamento' => 'Cundinamarca', 'referencia_publica' => null],
        ]]);
        $this->postJson($url, ['nombre' => '%%%'])->assertExactJson(['data' => []]);
        DB::table('tenants')->where('slug', 'inmaculada')->update(['public_directory' => false]);
        $this->postJson($url, ['nombre' => 'Inmaculada'])->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.subdominio', 'inmaculada-sur');
        $this->postJson(self::publicUrl('/api/publico/colegio'), ['codigo' => 'inmaculada'])
            ->assertOk()->assertJsonPath('codigo', 'inmaculada');
        $this->postJson(self::platformUrl(self::DIRECTORY), ['nombre' => 'Inmaculada'])->assertNotFound();
    }

    public function test_only_the_superadministrator_can_manage_the_recipient(): void
    {
        $review = self::platformUrl(self::INBOX).'/'.str_repeat('a', 24).'/revisada';
        $this->getJson(self::platformUrl(self::INBOX))->assertUnauthorized();
        $this->patchJson($review)->assertUnauthorized();
        $operator = User::create(['name' => 'Operador', 'email' => 'operator@example.test',
            'password' => 'Password!123', 'role' => 'rector', 'status' => User::STATUS_ACTIVE]);
        $this->withToken($operator->createToken('test')->plainTextToken)
            ->putJson(self::platformUrl(self::SETTING), ['correo' => 'otro@example.test'])->assertForbidden();
        $this->assertNull(PlatformDemoContact::email());
        $this->getJson(self::platformUrl(self::INBOX))->assertForbidden();
        $this->patchJson($review)->assertForbidden();
        $this->getJson(self::publicUrl('/api/platform/solicitudes-demo'))->assertNotFound();
        $this->getJson(self::schoolUrl('inmaculada', '/api/platform/solicitudes-demo'))->assertNotFound();
    }

    public function test_dashboard_counts_only_unreviewed_demos_after_submission_review_and_retry(): void
    {
        $url = self::platformUrl('/api/platform/dashboard/resumen');
        $admin = User::create(['name' => 'Admin', 'email' => 'dashboard@example.test', 'password' => 'Password!123',
            'role' => 'superadmin', 'status' => User::STATUS_ACTIVE]);
        $token = $admin->createToken('dashboard')->plainTextToken;
        $this->withToken($token)->getJson($url)->assertOk()->assertJsonPath('data.pendientes', []);

        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $this->withHeader('Origin', self::publicUrl())->postJson(self::publicUrl(self::PUBLIC_FORM), self::DATA)->assertOk();
        $this->postJson(self::publicUrl(self::PUBLIC_FORM), array_replace(self::DATA, ['colegio' => 'Colegio del Sur']))->assertOk();
        $this->flushHeaders();
        $this->withToken($token)->getJson($url)->assertOk()
            ->assertJsonPath('data.pendientes', [['tipo' => 'revisar_demo', 'cantidad' => 2]]);
        $tokens = array_column($this->getJson(self::platformUrl(self::INBOX))->assertOk()->json('data'), 'url_token');
        $review = self::platformUrl(self::INBOX).'/'.$tokens[0].'/revisada';
        $this->patchJson($review)->assertOk();
        $this->getJson($url)->assertOk()->assertJsonPath('data.pendientes.0.cantidad', 1);
        $this->patchJson($review)->assertOk();
        $this->getJson($url)->assertOk()->assertJsonPath('data.pendientes.0.cantidad', 1);
        $this->patchJson(self::platformUrl(self::INBOX).'/'.$tokens[1].'/revisada')->assertOk();
        $this->getJson($url)->assertOk()->assertJsonPath('data.pendientes', []);
    }

    public function test_the_request_is_received_even_if_email_is_disabled_or_fails(): void
    {
        Mail::fake();
        $this->withHeader('Origin', self::publicUrl())->postJson(self::publicUrl(self::PUBLIC_FORM), self::DATA)->assertOk();
        $this->assertDatabaseCount('platform_demo_requests', 1);
        PlatformDemoContact::save('demos@example.test');
        config(['mail.default' => 'log']);
        $this->postJson(self::publicUrl(self::PUBLIC_FORM), self::DATA)->assertOk();
        $this->assertDatabaseCount('platform_demo_requests', 2);
        $service = $this->mock(PlatformOutgoingMail::class);
        $service->shouldReceive('canDeliver')->once()->andReturn(true);
        $service->shouldReceive('mailer')->once()->andThrow(new \RuntimeException('SMTP unavailable'));
        $this->postJson(self::publicUrl(self::PUBLIC_FORM), self::DATA)->assertOk()->assertJsonMissingPath('url_token');
        $this->assertDatabaseCount('platform_demo_requests', 3);
        Mail::assertNothingSent();
    }

    public function test_inbox_filters_before_pagination_and_moves_a_reviewed_request_between_views(): void
    {
        $admin = User::create(['name' => 'Admin', 'email' => 'inbox@example.test', 'password' => 'Password!123',
            'role' => 'superadmin', 'status' => User::STATUS_ACTIVE]);
        $this->withToken($admin->createToken('inbox')->plainTextToken);
        $pending = PlatformDemoRequest::create([...self::DATA, 'url_token' => str_repeat('p', 24)]);
        $this->travel(1)->minute();
        $reviewed = [];
        for ($i = 0; $i < 25; $i++) {
            $reviewed[] = [...self::DATA, 'url_token' => \Illuminate\Support\Str::random(24),
                'created_at' => now(), 'updated_at' => now(), 'reviewed_at' => now()];
        }
        PlatformDemoRequest::insert($reviewed);

        $this->getJson(self::platformUrl(self::INBOX).'?estado=pendientes')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('last_page', 1)->assertJsonPath('data.0.url_token', $pending->url_token);
        $this->getJson(self::platformUrl(self::INBOX).'?estado=revisadas')->assertOk()->assertJsonCount(25, 'data')
            ->assertJsonPath('last_page', 1)->assertDontSee($pending->url_token);
        foreach (['?page=2', '?estado=todas&page=2'] as $search) {
            $this->getJson(self::platformUrl(self::INBOX).$search)->assertOk()->assertJsonCount(1, 'data')
                ->assertJsonPath('last_page', 2)->assertJsonPath('data.0.url_token', $pending->url_token);
        }
        $this->patchJson(self::platformUrl(self::INBOX).'/'.$pending->url_token.'/revisada')->assertOk();
        $this->getJson(self::platformUrl(self::INBOX).'?estado=pendientes')->assertOk()->assertJsonPath('data', []);
        $this->getJson(self::platformUrl(self::INBOX).'?estado=revisadas&page=2')->assertOk()->assertJsonPath('data.0.url_token', $pending->url_token);
        $this->getJson(self::platformUrl(self::INBOX).'?estado=desconocido')->assertUnprocessable()->assertJsonValidationErrors('estado');
    }

    public function test_requests_are_validated_and_bound_to_the_public_origin(): void
    {
        $this->postJson(self::publicUrl(self::PUBLIC_FORM), self::DATA)->assertForbidden();
        $this->withHeader('Origin', 'https://example.test')->postJson(self::publicUrl(self::PUBLIC_FORM), self::DATA)->assertForbidden();
        $this->withHeader('Origin', self::publicUrl())->postJson(self::publicUrl(self::PUBLIC_FORM), [
            'nombre' => '123', 'estudiantes' => 0, 'correo' => 'invalido',
        ])->assertUnprocessable()->assertJsonValidationErrors(['nombre', 'estudiantes', 'correo', 'colegio', 'cargo', 'celular']);
        $this->postJson(self::platformUrl('/api/publico/demo'), self::DATA)->assertNotFound();
        $this->postJson(self::schoolUrl('inmaculada', '/api/publico/demo'), self::DATA)->assertNotFound();
        $this->assertDatabaseCount('platform_demo_requests', 0);
        $this->postJson(self::publicUrl('/api/publico/colegio'), ['codigo' => 'app'])->assertNotFound();
        $this->postJson(self::publicUrl('/api/publico/colegio'), ['codigo' => 'https://otro.example'])->assertUnprocessable();
    }

    public function test_inbox_searches_school_or_contact_email_within_the_selected_status(): void
    {
        $admin = User::create(['name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'Password!123',
            'role' => 'superadmin', 'status' => User::STATUS_ACTIVE]);
        $this->withToken($admin->createToken('inbox')->plainTextToken);
        $pending = PlatformDemoRequest::create([...self::DATA, 'colegio' => 'Instituto Sierra Norte',
            'url_token' => str_repeat('p', 24)]);
        $reviewed = PlatformDemoRequest::create([...self::DATA, 'correo' => 'demo+sierra_norte@example.test',
            'url_token' => str_repeat('r', 24)]);
        $this->patchJson(self::platformUrl(self::INBOX).'/'.$reviewed->url_token.'/revisada')->assertOk();
        $this->travel(1)->minute();
        $others = [];
        for ($i = 0; $i < 25; $i++) {
            $others[] = [...self::DATA, 'url_token' => \Illuminate\Support\Str::random(24),
                'created_at' => now(), 'updated_at' => now()];
        }
        PlatformDemoRequest::insert($others);

        $this->getJson(self::platformUrl(self::INBOX).'?estado=todas&buscar=SIERRA')->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('last_page', 1);
        $this->getJson(self::platformUrl(self::INBOX).'?estado=pendientes&buscar=sierra')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.url_token', $pending->url_token);
        $this->getJson(self::platformUrl(self::INBOX).'?estado=revisadas&buscar=sierra')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.url_token', $reviewed->url_token);
        $this->getJson(self::platformUrl(self::INBOX).'?buscar='.rawurlencode('DEMO+SIERRA_NORTE@example.test'))->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.url_token', $reviewed->url_token);
        $this->getJson(self::platformUrl(self::INBOX).'?buscar=_')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson(self::platformUrl(self::INBOX).'?buscar=%25')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(self::platformUrl(self::INBOX).'?buscar='.str_repeat('a', 255))->assertUnprocessable()->assertJsonValidationErrors('buscar');
    }

    public function test_public_routes_return_home_and_form_has_a_submission_limit(): void
    {
        foreach (['auth', 'out', 'dashboard', 'entrar'] as $path) {
            $this->get(self::publicUrl('/').$path)->assertRedirect(config('frontend.url').'/');
        }
        $this->withHeader('Origin', self::publicUrl());
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson(self::publicUrl(self::PUBLIC_FORM), [])->assertUnprocessable();
        }
        $this->postJson(self::publicUrl(self::PUBLIC_FORM), [])->assertTooManyRequests();
    }
}
