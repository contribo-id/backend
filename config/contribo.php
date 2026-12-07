<?php

/** Aturan bisnis contribo. Ubah di sini, bukan di controller. */
return [
    'frontend_url' => env('FRONTEND_URL', 'http://localhost:5173'),

    // Hanya repo milik organisasi ini yang boleh didaftarkan (docs/01).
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
