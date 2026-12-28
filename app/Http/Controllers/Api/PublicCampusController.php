<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Mail\CampusDemoRequest;
use App\Models\PlatformDemoRequest;
use App\Models\Tenant;
use App\Services\ContactNumbers;
use App\Services\Ingreso\EnrollmentSubmission;
use App\Services\PlatformDemoContact;
use App\Services\PlatformOutgoingMail;
use App\Support\InstitutionInput;
use App\Support\PersonInput;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Exception;

final class PublicCampusController
{
    public function searchSchools(Request $request): JsonResponse
    {
        $data = $request->validate(['nombre' => ['required', 'string', 'min:3', 'max:120']]);
        $pattern = '%'.strtr($data['nombre'], ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
        $schools = Tenant::query()->where('public_directory', true)
            ->where('tipo', Tenant::TIPO_COLEGIO)->whereNull('parent_id')
            ->whereIn('status', [Tenant::STATUS_ACTIVE, Tenant::STATUS_CONFIGURING])
            ->where('slug', '!=', 'app')
            ->whereHas('domains', fn ($q) => $q->whereColumn('domains.domain', 'tenants.slug'))
            ->whereRaw("LOWER(name) LIKE LOWER(?) ESCAPE '!'", [$pattern])
            ->orderBy('name')->orderBy('slug')->limit(10)
            ->toBase()->get(['name as nombre', 'slug as subdominio', 'departamento', 'municipio', 'referencia_publica']);
        $departments = array_column(EnrollmentSubmission::geography(), null, 'codigo');
        foreach ($schools as $school) {
            $department = $departments[$school->departamento] ?? null;
            $municipalities = array_column($department['municipios'] ?? [], 'nombre', 'codigo');
            $municipality = $municipalities[$school->municipio] ?? null;
            $school->departamento = $department ? Str::title($department['nombre']) : null;
            $school->municipio = $municipality ? Str::title($municipality) : null;
        }

        return response()->json(['data' => $schools])->header('Cache-Control', 'no-store');
    }

    public function school(Request $request): JsonResponse
    {
        $label = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';
        $data = $request->validate(['codigo' => ['bail', 'required', 'string', 'max:127', "regex:/\A$label(?:\.$label)?\z/D"]], [
            'codigo.regex' => 'Escribe solo el subdominio, por ejemplo inmaculada o norte.inmaculada.',
        ], ['codigo' => 'subdominio']);
        $code = $data['codigo'];
        $registered = $code !== 'app' && Tenant::whereHas('domains', fn ($q) => $q->where('domain', $code))->exists();
        if (! $registered) {
            return response()->json(['message' => 'No encontramos ese colegio o sede. Revisa el subdominio.'], 404);
        }

        return response()->json(['codigo' => $code]);
    }

    public function demo(Request $request): JsonResponse
    {
        $data = $request->validate([
            'nombre' => ['bail', 'required', 'string', 'max:120', PersonInput::name()],
            'correo' => ['bail', 'required', 'string', 'max:254', 'email:rfc', 'not_regex:/[\r\n]/'],
            'celular' => ['bail', 'required', 'string', 'max:32'],
            'colegio' => ['bail', 'required', 'string', 'max:180', InstitutionInput::name()],
            'cargo' => ['bail', 'required', 'string', 'max:80', InstitutionInput::text()],
            'estudiantes' => ['required', 'integer', 'between:1,1000000'],
        ]);
        $data['celular'] = ContactNumbers::normalize($data['celular'], ContactNumbers::countryForNumber($data['celular']), 'celular');
        $demo = PlatformDemoRequest::create(['url_token' => Str::random(24), ...$data]);

        try {
            $recipient = PlatformDemoContact::email();
            if ($recipient && PlatformDemoContact::canDeliver()) {
                app(PlatformOutgoingMail::class)->mailer()->to($recipient)->send(new CampusDemoRequest($data));
            }
        } catch (Exception $e) {
            Log::warning('No se pudo notificar por correo una solicitud de demo registrada.', [
                'solicitud' => $demo->url_token, 'type' => $e::class,
            ]);
        }

        return response()->json(['message' => 'Solicitud enviada. El equipo de GirCampus te contactará.']);
    }
}
