<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Academico\DatosInstitucionales;
use App\Models\User;
use App\Support\Storage\StorageService;
use Illuminate\Support\Facades\Storage;

final class TenantOnboarding
{
    public static function logoPath(): string
    {
        return StorageService::tenantFolder(tenant()).'/branding/logo.png';
    }

    public static function logoReadPath(): string
    {
        $configured = DatosInstitucionales::query()->first()?->logo_principal;
        if ($configured && Storage::disk('tenant')->exists($configured)) return $configured;
        $path = self::logoPath();
        if (Storage::disk('tenant')->exists($path)) {
            return $path;
        }

        // Existing colleges remain readable until their files are reorganized.
        $legacy = (string) tenant()->getKey().'/branding/logo.png';

        return Storage::disk('tenant')->exists($legacy) ? $legacy : $path;
    }

    public static function logoFile(): ?string
    {
        $disk = Storage::disk('tenant');
        $path = self::logoReadPath();

        return $disk->exists($path) ? $disk->path($path) : null;
    }

    public static function logoUrl(?DatosInstitucionales $institution = null): ?string
    {
        $file = self::logoFile();
        if ($file === null) {
            return null;
        }

        $institution ??= DatosInstitucionales::query()->first();
        $version = substr($institution?->logo_version
            ?: hash_file('sha256', $file), 0, 12);

        return '/api/branding/logo?v='.$version;
    }

    public static function institutionalComplete(): bool
    {
        return self::complete(DatosInstitucionales::query()->first());
    }

    private static function complete(?DatosInstitucionales $datos): bool
    {
        if ($datos === null || ! Storage::disk('tenant')->exists(self::logoReadPath())) {
            return false;
        }

        foreach (['nombre', 'nit', 'resolucion_men', 'direccion', 'telefono', 'correo'] as $field) {
            if (trim((string) $datos->{$field}) === '') {
                return false;
            }
        }

        return true;
    }

    public static function institutionRequired(User $user): bool
    {
        return ! self::institutionalComplete()
            && $user->can('config.identidad');
    }

    public static function status(User $user): array
    {
        $institution = DatosInstitucionales::query()->first();
        $institutionRequired = ! self::complete($institution)
            && $user->can('config.identidad');
        $passwordRequired = (bool) $user->must_change_password;

        return [
            'required' => $passwordRequired || $institutionRequired,
            'password_required' => $passwordRequired,
            'institution_required' => $institutionRequired,
            'institution' => $institution?->only([
                'nombre', 'nit', 'resolucion_men', 'direccion', 'telefono', 'correo',
            ]) ?? [
                'nombre' => tenant()?->legal_name ?: tenant()?->name,
                'nit' => tenant()?->nit,
                'resolucion_men' => null,
                'direccion' => null,
                'telefono' => null,
                'correo' => null,
            ],
            'logo_url' => self::logoUrl($institution),
        ];
    }
}
