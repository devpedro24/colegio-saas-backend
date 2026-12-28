<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Platform;

use App\Models\PlatformMailSetting;
use App\Services\PlatformOutgoingMail;
use App\Support\Audit\AuditLogger;
use App\Support\InstitutionInput;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class OutgoingMailController
{
    public function show(PlatformOutgoingMail $mail): JsonResponse
    {
        return response()->json([
            'conexion' => $mail->settings()?->only(['host', 'port', 'email', 'sender_name', 'username']),
            'servidores' => config('mail.platform_smtp_hosts'),
        ]);
    }

    public function update(Request $request, PlatformOutgoingMail $mail): JsonResponse
    {
        abort_if(app()->isProduction() && ! $request->isSecure(), 403, 'Configura la conexión mediante HTTPS.');
        $data = $request->validate([
            'host' => ['required', 'string', Rule::in(config('mail.platform_smtp_hosts'))],
            'port' => ['required', 'integer', Rule::in([465, 587])],
            'email' => ['bail', 'required', 'string', 'max:254', 'email:rfc', 'not_regex:/[\r\n]/'],
            'sender_name' => ['bail', 'required', 'string', 'max:120', InstitutionInput::name()],
            'username' => ['bail', 'required', 'string', 'max:254', InstitutionInput::text()],
            'app_password' => ['nullable', 'string', 'max:1024', 'not_regex:/[\r\n\x00]/'],
        ]);

        $lock = Cache::lock('platform-outgoing-mail', 90);
        abort_unless($lock->get(), 409, 'Ya se está verificando la conexión. Inténtalo de nuevo en unos segundos.');
        try {
            $candidate = $mail->settings() ?? new PlatformMailSetting;
            $password = $data['app_password'] ?? null;
            unset($data['app_password']);
            $candidate->fill($data);
            if ($password !== null) {
                $candidate->app_password = $candidate->host === 'smtp.gmail.com' ? str_replace(' ', '', $password) : $password;
            } elseif (! $candidate->exists || $candidate->isDirty(['host', 'port', 'username', 'email'])) {
                throw ValidationException::withMessages(['app_password' => 'Introduce la clave del remitente para verificar esta conexión.']);
            }
            $candidate->key = 'platform';
            try {
                $mail->verify($candidate);
            } catch (\Throwable) {
                // SMTP exceptions may contain authentication dialogue.
                return response()->json(['message' => 'No se pudo verificar la conexión SMTP. Revisa la cuenta y la clave.'], 422);
            }
            DB::connection(config('tenancy.database.central_connection'))->transaction(function () use ($candidate, $request) {
                $candidate->save();
                AuditLogger::platform($request->user(), 'UPDATE', 'platform.outgoing-mail', null, null,
                    $candidate->only(['host', 'port', 'email']));
            });
        } finally {
            $lock->release();
        }

        return $this->show($mail);
    }
}
