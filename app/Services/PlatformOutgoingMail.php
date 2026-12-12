<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\PlatformMailSetting;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;

class PlatformOutgoingMail
{
    public function settings(): ?PlatformMailSetting
    {
        return PlatformMailSetting::find('platform');
    }

    public function canDeliver(): bool
    {
        return PlatformMailSetting::whereKey('platform')->exists() || in_array(
            config('mail.mailers.'.config('mail.default').'.transport'),
            ['smtp', 'sendmail', 'ses', 'ses-v2', 'postmark', 'resend', 'mailgun'], true
        );
    }

    public function mailer(?PlatformMailSetting $settings = null)
    {
        $settings ??= $this->settings();
        if (! $settings) {
            return Mail::mailer();
        }

        $mailer = Mail::build([
            'transport' => 'smtp', 'scheme' => $settings->port === 465 ? 'smtps' : 'smtp',
            'host' => $settings->host, 'port' => $settings->port, 'require_tls' => true,
            'username' => $settings->username, 'password' => $settings->app_password, 'timeout' => 10,
        ]);
        $mailer->alwaysFrom($settings->email, $settings->sender_name);

        return $mailer;
    }

    public function verify(PlatformMailSetting $candidate): void
    {
        $transport = $this->mailer($candidate)->getSymfonyTransport();
        if (! $transport instanceof SmtpTransport) {
            throw new \RuntimeException('Se requiere una conexión SMTP.');
        }
        try {
            $transport->start();
        } finally {
            $transport->stop();
        }
    }
}
