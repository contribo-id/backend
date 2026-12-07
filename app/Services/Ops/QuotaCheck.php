<?php

namespace App\Services\Ops;

use App\Models\EmailLog;
use App\Models\Issue;
use FilesystemIterator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/** Penjaga kuota shared hosting: disk, log, email, job gagal, dan stok issue (docs/04 §5). */
class QuotaCheck
{
    private const GIGABYTE = 1_000_000_000;

    public function __construct(private Alert $alert) {}

    public function run(): void
    {
        $this->trimLogs();
        File::delete(public_path('error_log'));
        $this->checkDisk();
        $this->checkEmail();
        $this->checkFailedJobs();
        $this->checkIssueStock();
    }

    /** Rotasi harian tidak membatasi ukuran; hapus yang tertua sampai total di bawah batas. */
    public function trimLogs(?string $directory = null, int $maxBytes = 100_000_000): void
    {
        $logs = collect(File::glob(($directory ?? storage_path('logs')).'/*.log'))
            ->sortBy(fn (string $path) => filemtime($path))->values();
        $total = $logs->sum(fn (string $path) => filesize($path));

        foreach ($logs as $index => $path) {
            if ($total <= $maxBytes) {
                return;
            }
            $total -= filesize($path);
            // Berkas terbaru sedang ditulis: dikosongkan, bukan dihapus.
            $index === $logs->count() - 1 ? File::put($path, '') : File::delete($path);
        }
    }

    /** disk_free_space() melaporkan partisi server, jadi pemakaian akun dihitung sendiri. */
    private function checkDisk(): void
    {
        $home = config('contribo.account_home');
        if (! $home || ! is_dir($home)) {
            return;
        }

        $bytes = 0;
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($home, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY,
            RecursiveIteratorIterator::CATCH_GET_CHILD,
        );
        foreach ($files as $file) {
            $bytes += $file->isFile() && ! $file->isLink() ? $file->getSize() : 0;
        }

        if (DB::getDriverName() !== 'sqlite') {
            $bytes += (int) DB::selectOne(
                'SELECT COALESCE(SUM(data_length + index_length), 0) AS size FROM information_schema.tables WHERE table_schema = DATABASE()'
            )->size;
        }

        $used = round($bytes / self::GIGABYTE, 2);
        if ($bytes >= 2.7 * self::GIGABYTE) {
            $this->alert->send('disk', "Disk {$used} GB dari 3 GB: jalankan mode hemat (docs/04 §5.2).", 'critical');
        } elseif ($bytes >= 2.4 * self::GIGABYTE) {
            $this->alert->send('disk', "Disk {$used} GB dari 3 GB: bersihkan backup dan log lama.");
        }
    }

    private function checkEmail(): void
    {
        $sent = EmailLog::where('sent_at', '>=', now()->subDay())->count();
        if ($sent >= config('mail.daily_cap') * 0.8) {
            $this->alert->send('email', "{$sent} email dalam 24 jam, mendekati batas harian.");
        }
    }

    private function checkFailedJobs(): void
    {
        $failed = DB::table('failed_jobs')->where('failed_at', '>=', now()->subDay())->count();
        if ($failed > 5) {
            $this->alert->send('failed-jobs', "{$failed} job gagal dalam 24 jam.", $failed > 50 ? 'critical' : 'warning');
        }
    }

    /** Funnel berhenti bila issue habis; hanya bidang yang punya project aktif yang diperiksa. */
    private function checkIssueStock(): void
    {
        $areas = DB::table('projects')->where('is_active', true)->distinct()->pluck('category');

        foreach ($areas as $area) {
            $ready = Issue::where('state', 'open')
                ->whereHas('project', fn ($q) => $q->where('is_active', true)->where('category', $area))
                ->whereDoesntHave('claims', fn ($q) => $q->where('status', 'active'))->count();

            if ($ready < 8) {
                $this->alert->send("issue-stock:{$area}", "Bidang {$area} hanya punya {$ready} issue siap klaim.");
            }
        }
    }
}
