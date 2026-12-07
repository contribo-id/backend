<?php

namespace Database\Seeders;

use App\Models\LearningModule;
use Illuminate\Database\Seeder;

/** Materi awal onboarding Git/GitHub. Aman dijalankan berulang. */
class LearningModuleSeeder extends Seeder
{
    public function run(): void
    {
        $modules = [
            [
                'slug' => 'dasar-git',
                'title' => 'Dasar Git',
                'summary' => 'Clone, commit, dan push perubahan pertama kamu.',
                'body' => "## Siapkan identitas\n\n```bash\ngit config --global user.name \"Nama Kamu\"\ngit config --global user.email \"email@kamu.com\"\n```\n\n## Alur dasar\n\n```bash\ngit clone <url-repo>\ngit status\ngit add <file>\ngit commit -m \"Pesan yang menjelaskan perubahan\"\ngit push\n```",
            ],
            [
                'slug' => 'fork-dan-branch',
                'title' => 'Fork dan Branch',
                'summary' => 'Bekerja di salinan repo milikmu tanpa mengganggu main.',
                'body' => "1. Tekan **Fork** di halaman repo.\n2. Clone fork milikmu.\n3. Buat branch baru:\n\n```bash\ngit switch -c perbaiki-validasi-form\n```\n\nSatu branch untuk satu issue.",
            ],
            [
                'slug' => 'pull-request-pertama',
                'title' => 'Pull Request Pertama',
                'summary' => 'Membuka PR dan menanggapi review.',
                'body' => "1. Push branch ke fork: `git push -u origin nama-branch`\n2. Buka Pull Request ke repo asal.\n3. Tulis `Closes #nomor` agar terhubung ke issue.\n4. Tanggapi review dengan commit tambahan di branch yang sama.\n\nPR kecil lebih cepat direview.",
            ],
        ];

        foreach ($modules as $position => $module) {
            LearningModule::updateOrCreate(['slug' => $module['slug']], [...$module, 'position' => $position + 1, 'is_published' => true]);
        }
    }
}
