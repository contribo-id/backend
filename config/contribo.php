<?php

/** Aturan bisnis contribo. Ubah di sini, bukan di controller. */
$frontendUrl = rtrim(env('FRONTEND_URL', 'http://localhost:5173'), '/');
$frontendRedirectUrls = array_values(array_unique(array_filter(array_map(
    static fn (string $url): string => rtrim(trim($url), '/'),
    array_merge(
        [$frontendUrl],
        // localhost hanya default di lingkungan lokal; di produksi harus diisi eksplisit lewat .env.
        explode(',', env('FRONTEND_REDIRECT_URLS', env('APP_ENV', 'production') === 'production' ? '' : 'http://localhost:5173')),
    ),
))));
$localFrontendOrigins = array_values(array_filter(
    $frontendRedirectUrls,
    static fn (string $url): bool => in_array(parse_url($url, PHP_URL_HOST), ['localhost', '127.0.0.1'], true),
));

return [
    'frontend_url' => $frontendUrl,
    'frontend_redirect_urls' => $frontendRedirectUrls,
    'local_frontend_origins' => $localFrontendOrigins,

    // Project yang dibuat admin dibatasi ke organisasi ini; user menghubungkan repo sendiri.
    'github_org' => env('GITHUB_ORG', 'contribo-id'),

    // true di shared hosting (tanpa worker): scheduler yang menguras queue.
    'drain_queue_via_scheduler' => (bool) env('QUEUE_DRAIN_VIA_SCHEDULER', false),

    // Folder akun hosting yang dihitung pemakaian disknya; kosong berarti tidak diperiksa.
    'account_home' => env('ACCOUNT_HOME'),

    'categories' => ['web', 'mobile', 'uiux', 'data-ai', 'devops', 'tools'],
    'levels' => ['beginner', 'intermediate', 'advanced'],
    'chat_platforms' => ['discord', 'slack', 'matrix'],
    'board_statuses' => ['todo', 'doing', 'review', 'done'],

    'claim_max_active' => 2,
    'claim_days' => 7,

    'labels' => [
        'valid' => 'contribo:valid',
        'invalid' => 'contribo:invalid',
        'good_first_issue' => 'good first issue',
    ],

    // Checklist bawaan bila project tidak menulis panduannya sendiri.
    'default_contribution_steps' => [
        'Fork repositori ke akun GitHub kamu',
        'Buat branch baru dari main',
        'Kerjakan perubahan dan jalankan test',
        'Buka Pull Request dengan "Closes #nomor-issue"',
        'Tanggapi review sampai di-merge',
    ],

    'badges' => [
        'first-contribution' => ['name' => 'Kontribusi Pertama', 'description' => '1 PR terverifikasi'],
        'five-contributions' => ['name' => 'Kontributor Aktif', 'description' => '5 PR terverifikasi'],
        'multi-discipline' => ['name' => 'Lintas Bidang', 'description' => 'PR terverifikasi di 2 kategori berbeda'],
        'mentor-endorsed' => ['name' => 'Direkomendasikan Mentor', 'description' => 'Mendapat rekomendasi kerja dari mentor'],
    ],
];
