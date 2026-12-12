<?php

$origin = \App\Support\CampusOrigin::configured();
$baseDomain = $origin->host;
$platformDomain = 'app.'.$baseDomain;

return [
    'url' => $origin->url(),
    'base_domain' => $baseDomain,
    'public_hosts' => $baseDomain === 'localhost' ? ['localhost', '127.0.0.1', '[::1]'] : [$baseDomain],
    'platform_domain' => $platformDomain,
    'platform_url' => $origin->platformUrl(),
];
