<?php

// Hanya frontend resmi yang boleh memanggil API dengan cookie.
$frontendUrl = rtrim(env('FRONTEND_URL', 'http://localhost:5173'), '/');
$allowedOrigins = array_values(array_unique(array_filter(array_map(
    static fn (string $url): string => rtrim(trim($url), '/'),
    array_merge(
        [$frontendUrl],
        // localhost hanya default di lingkungan lokal; di produksi harus diisi eksplisit lewat .env.
        explode(',', env('FRONTEND_REDIRECT_URLS', env('APP_ENV', 'production') === 'production' ? '' : 'http://localhost:5173')),
    ),
))));

return [
    'paths' => ['api/*', 'auth/*', 'sanctum/csrf-cookie', 'logout'],
    'allowed_methods' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],
    'allowed_origins' => $allowedOrigins,
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['Accept', 'Content-Type', 'X-Requested-With', 'X-CSRF-TOKEN', 'X-XSRF-TOKEN'],
    'exposed_headers' => [],
    'max_age' => 600,
    'supports_credentials' => true,
];
