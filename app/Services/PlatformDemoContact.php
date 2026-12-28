<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\DB;

final class PlatformDemoContact
{
    public static function email(): ?string
    {
        return DB::connection(config('tenancy.database.central_connection'))
            ->table('platform_contact_settings')->where('key', 'demo')->value('demo_email');
    }

    public static function save(?string $email): void
    {
        DB::connection(config('tenancy.database.central_connection'))->table('platform_contact_settings')->upsert(
            [['key' => 'demo', 'demo_email' => $email, 'created_at' => now(), 'updated_at' => now()]],
            ['key'], ['demo_email', 'updated_at']
        );
    }

    public static function canDeliver(): bool
    {
        return app(PlatformOutgoingMail::class)->canDeliver();
    }
}
