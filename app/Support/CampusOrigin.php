<?php

declare(strict_types=1);

namespace App\Support;

use InvalidArgumentException;

/** Origen público del campus. Los subdominios comparten el esquema y el puerto. */
final readonly class CampusOrigin
{
    public string $host;
    private string $scheme;
    private string $port;

    public function __construct(string $url)
    {
        $parts = parse_url(trim($url));
        if (! is_array($parts) || ! in_array($parts['scheme'] ?? '', ['https', 'http'], true)
            || empty($parts['host']) || ! filter_var($parts['host'], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || ! in_array($parts['path'] ?? '', ['', '/'], true)
            || array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($parts))) {
            throw new InvalidArgumentException('FRONTEND_URL debe ser un origen HTTP o HTTPS con nombre de dominio.');
        }
        $this->host = strtolower($parts['host']);
        $this->scheme = $parts['scheme'];
        $port = $parts['port'] ?? null;
        $this->port = $port && $port !== ($this->scheme === 'https' ? 443 : 80) ? ':'.$port : '';
    }

    public static function configured(): self
    {
        return new self((string) env('FRONTEND_URL', 'http://localhost:5173'));
    }

    public function url(?string $host = null): string
    {
        return $this->scheme.'://'.($host ?? $this->host).$this->port;
    }

    public function platformUrl(): string
    {
        return $this->url('app.'.$this->host);
    }
}
