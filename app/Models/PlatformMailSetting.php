<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Rbac\CentralModel;

final class PlatformMailSetting extends CentralModel
{
    protected $table = 'platform_outgoing_mail';
    protected $primaryKey = 'key';
    public $incrementing = false;
    protected $keyType = 'string';
    protected $fillable = ['host', 'port', 'email', 'sender_name', 'username', 'app_password'];
    protected $hidden = ['app_password'];

    protected function casts(): array
    {
        return ['app_password' => 'encrypted', 'port' => 'integer'];
    }
}
