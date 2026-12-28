<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Rbac\CentralModel;

final class PlatformDemoRequest extends CentralModel
{
    protected $primaryKey = 'url_token';
    protected $keyType = 'string';
    public $incrementing = false;
    protected $fillable = ['url_token', 'nombre', 'correo', 'celular', 'colegio', 'cargo', 'estudiantes'];

    protected function casts(): array
    {
        return ['reviewed_at' => 'datetime', 'estudiantes' => 'integer'];
    }
}
