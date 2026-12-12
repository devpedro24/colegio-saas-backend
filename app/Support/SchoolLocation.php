<?php

declare(strict_types=1);

namespace App\Support;

use App\Services\Ingreso\EnrollmentSubmission;
use Illuminate\Validation\Rule;

final class SchoolLocation
{
    public static function rules(mixed $departmentCode): array
    {
        $departments = array_column(EnrollmentSubmission::geography(), null, 'codigo');
        $department = is_string($departmentCode) ? ($departments[$departmentCode] ?? null) : null;

        return [
            'departamento' => ['bail', 'nullable', 'string', 'size:2', Rule::in(array_column($departments, 'codigo'))],
            'municipio' => ['bail', 'nullable', 'string', 'size:5', Rule::in(array_column($department['municipios'] ?? [], 'codigo'))],
            'referencia_publica' => ['bail', 'nullable', 'string', 'max:80', InstitutionInput::text()],
        ];
    }
}
