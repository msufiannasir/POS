<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

/**
 * DESKTOP CODE SELF-UPDATER — desktop side (Milestone 1).
 *
 * Checks the cloud for a newer signed code release and, if found, downloads + verifies + stages it
 * for launch.bat to apply on the next relaunch. SECURITY — everything is verified BEFORE a single
 * byte is extracted, in this exact order:
 *   1. fetch the manifest ONLY from the pinned CLOUD_SYNC_BASE_URL (reject other host),
 *   2. verify the manifest SIGNATURE with the bundled PUBLIC key (reject if invalid/tampered),
 *   3. anti-replay: reject unless manifest.version > local version (no downgrade / re-apply),
 *   4. download the zip from the signed URL + verify SHA-256 against the signed manifest,
 *   5. only now extract into update-staging\ + write update.flag for launch.bat.
 *
 * Idempotent + safe to re-run. The desktop holds the PUBLIC key only — it can verify, never sign.
 * Desktop-only (SYNC_ROLE=desktop). No-op on the cloud.
 */
class CodeUpdate extends Command
{
    protected $signature = 'code:update {--check : Only report whether an update is available, do not download}';
    protected $description = 'Check + stage a signed code update from the cloud (desktop installs only).';

    public function handle(): int
    {
        if (config('sync.role') !== 'desktop') {
            $this->warn('code:update only runs on desktop installs (SYNC_ROLE=desktop).');
            return self::SUCCESS;
        }

        $base  = rtrim((string) config('sync.base_url'), '/');
        $token = (string) config('sync.token');
        if ($base === '' || $token === '') {
            $this->error('CLOUD_SYNC_BASE_URL and CLOUD_SYNC_TOKEN must be configured.');
            return self::FAILURE;
        }

        $local = trim((string) @file_get_contents(base_path('version.txt')));

        // 1) fetch the manifest from the PINNED cloud host only
        try {
            $resp = Http::withOptions(['verify' => \App\Support\CloudCa::verify()])->withToken($token)->acceptJson()->timeout(15)->get($base . '/api/code/manifest');
        } catch (\Throwable $e) {
            $this->warn('Cloud unreachable — will retry later.');
            return self::SUCCESS;
        }
        if (!$resp->successful()) {
            $this->warn('Manifest check failed (HTTP ' . $resp->status() . ') — will retry later.');
            return self::SUCCESS;
        }
        $m = (array) $resp->json();
        if (empty($m['published'])) {
            $this->info('No update published. (local ' . $local . ')');
            return self::SUCCESS;
        }

        // 2) verify the signature with the bundled public key
        $pubPath = storage_path('app/code-update/publisher-public.key');
        if (!is_file($pubPath)) {
            $this->error('No publisher public key bundled — cannot verify updates. Refusing.');
            return self::FAILURE;
        }
        $canonical = implode('|', [$m['version'] ?? '', $m['sha256'] ?? '', $m['size'] ?? '', $m['published_at'] ?? '']);
        $verified = openssl_verify($canonical, base64_decode((string) ($m['signature'] ?? '')), file_get_contents($pubPath), OPENSSL_ALGO_SHA256);
        if ($verified !== 1) {
            $this->error('Update signature INVALID — refusing (possible tampering).');
            return self::FAILURE;
        }

        // 3) anti-replay — only forward
        if ($this->cmpVersion((string) $m['version'], $local) <= 0) {
            $this->info('Already up to date (local ' . $local . ', cloud ' . $m['version'] . ').');
            return self::SUCCESS;
        }

        $this->info("Update available: {$local} -> {$m['version']}");
        if ($this->option('check')) {
            return self::SUCCESS;
        }

        // staging dir = %APPDATA%\<InstallDirName>\update-staging
        $install = dirname(base_path());               // ...\ElitePOS-<slug>
        $siteDir = basename($install);
        $appdir  = rtrim((string) getenv('APPDATA'), '\\/') . DIRECTORY_SEPARATOR . $siteDir;
        $staging = $appdir . DIRECTORY_SEPARATOR . 'update-staging';
        // clean any previous staging (idempotent re-run)
        $this->rrmdir($staging);
        @mkdir($staging, 0775, true);

        // 4) download the signed artifact + verify SHA-256
        $url = $base . ($m['download'] ?? '');
        $zip = $staging . DIRECTORY_SEPARATOR . 'package.zip';
        try {
            $dl = Http::withOptions(['verify' => \App\Support\CloudCa::verify()])->timeout(600)->sink($zip)->get($url);
            if (!$dl->successful()) {
                $this->error('Download failed (HTTP ' . $dl->status() . ').');
                return self::FAILURE;
            }
        } catch (\Throwable $e) {
            $this->error('Download error: ' . $e->getMessage());
            return self::FAILURE;
        }
        $sha = hash_file('sha256', $zip);
        if (!hash_equals((string) $m['sha256'], (string) $sha)) {
            $this->error('SHA-256 MISMATCH — corrupt/tampered download, refusing. (deleting)');
            @unlink($zip);
            return self::FAILURE;
        }

        // 5) extract the complete www tree into staging\www, then write update.flag
        $wwwOut = $staging . DIRECTORY_SEPARATOR . 'www';
        $za = new \ZipArchive();
        if ($za->open($zip) !== true) {
            $this->error('Cannot open downloaded package.');
            return self::FAILURE;
        }
        @mkdir($wwwOut, 0775, true);
        $za->extractTo($wwwOut);
        $za->close();

        file_put_contents($staging . DIRECTORY_SEPARATOR . 'update.flag', (string) $m['version']);
        $this->info("Staged {$m['version']} at {$staging}. It will apply on the next relaunch.");
        return self::SUCCESS;
    }

    private function cmpVersion(string $a, string $b): int
    {
        $pa = array_map('intval', array_pad(explode('.', $a), 3, 0));
        $pb = array_map('intval', array_pad(explode('.', $b), 3, 0));
        for ($i = 0; $i < 3; $i++) {
            if (($pa[$i] ?? 0) !== ($pb[$i] ?? 0)) {
                return ($pa[$i] ?? 0) <=> ($pb[$i] ?? 0);
            }
        }
        return 0;
    }

    private function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $i) {
            $i->isDir() ? @rmdir($i->getPathname()) : @unlink($i->getPathname());
        }
        @rmdir($dir);
    }
}
