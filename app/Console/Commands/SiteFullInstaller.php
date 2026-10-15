<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

/**
 * Build ONE company's SINGLE-FILE desktop installer (engine + that company's data in one .exe)
 * and place it in the per-site full-installer downloads folder, so the super-admin "Download"
 * button can serve a ready file. Unlike the split Engine + Data pack, this is ONE download per
 * site that installs everything and runs ONLY that company — no engine step, no multi-site
 * switching. Each site installs into its OWN folder (Programs\ElitePOS-<slug>) with its OWN data
 * dir (%APPDATA%\ElitePOS-<slug>), so several single-site apps coexist independently on one PC.
 *
 *   storage/app/desktop/full/{id}/Techsols-POS-{slug}-Setup.exe   (the full installer, ~200MB)
 *   storage/app/desktop/full/{id}/status.json                     ({state, slug, size, at})
 *
 * status.json state: building | ready | error. The Download UI polls it.
 *
 * Orchestrates: mint the site's sync token -> site:export (seed) -> build-site.ps1 (assemble
 * engine + seed the data + compile). The compile is ~10-12 min, so callers run this DETACHED
 * (see DesktopController) and the UI shows a "Building…" timer.
 *
 * WINDOWS ONLY (needs PowerShell + Inno Setup). On a non-Windows host it records an error.
 */
class SiteFullInstaller extends Command
{
    protected $signature = 'site:full-installer {company : Company id} {--skip-compile : Stage only, no .exe}';
    protected $description = 'Build a company\'s SINGLE-FILE desktop installer (engine + data in one .exe).';

    public function handle(): int
    {
        $id = (int) $this->argument('company');
        $co = DB::table('companies')->where('id', $id)->first();
        if (!$co) {
            $this->error("Company {$id} not found.");
            return self::FAILURE;
        }

        $slug = preg_replace('/[^a-z0-9\-]/i', '', (string) ($co->slug ?? '')) ?: ('site' . $id);
        $fullDir = storage_path("app/desktop/full/{$id}");
        @mkdir($fullDir, 0775, true);

        $this->writeStatus($fullDir, ['state' => 'building', 'kind' => 'full', 'slug' => $slug, 'company' => $id, 'at' => now()->toIso8601String()]);

        if (stripos(PHP_OS, 'WIN') !== 0) {
            $this->writeStatus($fullDir, ['state' => 'error', 'kind' => 'full', 'slug' => $slug, 'company' => $id, 'message' => 'Installer build requires a Windows host with Inno Setup.', 'at' => now()->toIso8601String()]);
            $this->error('Not a Windows host - cannot build the installer here.');
            return self::FAILURE;
        }

        try {
            // 1) the site's admin + a Passport token so the installed app syncs when online
            // Never the platform super-admin: its token isn't limited to one site (RestrictDesktopToken refuses it).
            $admin = User::where('company_id', $id)->where('statut', 1)->where('is_super_admin', 0)->orderBy('id')->first();
            if (!$admin) {
                throw new \RuntimeException("Company {$id} has no active admin user to tie the sync token to.");
            }
            $token = $this->mintToken($admin, $id);

            // 2) export this company's data seed
            $seed = storage_path("app/desktop/build/site-{$id}.sql");
            @mkdir(dirname($seed), 0775, true);
            Artisan::call('site:export', ['company' => $id, '--out' => $seed]);
            $this->line(trim(Artisan::output()));

            // 3) allocate this site's UNIQUE local DB port (reuses a freed port if available) so
            //    its installer never collides with another single-site app on the same PC.
            $dbPort = \App\Support\PortAllocator::forCompany($id);
            $this->line("Site DB port: {$dbPort}");

            // 4) build the SINGLE-FILE installer via build-site.ps1 (engine + seeded data, ~10-12 min)
            $ps1 = base_path('deploy/desktop/build-site.ps1');
            $cloud = rtrim(config('app.url'), '/');
            // If licensing is ON for this site, bake the install-time key gate into the installer
            // (online verify + bind this machine). OFF (default) => no key prompt, as before.
            $requireKey = (isset($co->require_activation) && $co->require_activation) ? 1 : 0;
            $args = [
                'powershell', '-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', $ps1,
                '-CompanyId', (string) $id, '-Slug', $slug, '-Token', $token,
                '-SeedFile', $seed, '-CloudUrl', $cloud, '-DbPort', (string) $dbPort,
                '-RequireKey', (string) $requireKey,
            ];
            if ($this->option('skip-compile')) {
                $args[] = '-SkipCompile';
            }
            $proc = new Process($args);
            // Engine LZMA2 compress is ~10-12 min idle, but under heavy CPU load (another build
            // running, or the dev box busy) it can stretch far past that — 2400s timed e2e out.
            // 90 min gives generous headroom so a slow-but-progressing compile is never killed.
            $proc->setTimeout(5400);
            $proc->run(function ($type, $buffer) { $this->getOutput()->write($buffer); });
            if (!$proc->isSuccessful()) {
                throw new \RuntimeException('build-site.ps1 failed (exit ' . $proc->getExitCode() . ')');
            }

            if ($this->option('skip-compile')) {
                $this->writeStatus($fullDir, ['state' => 'assembled', 'kind' => 'full', 'slug' => $slug, 'company' => $id, 'at' => now()->toIso8601String()]);
                $this->info("Staged (no compile) for company {$id}.");
                return self::SUCCESS;
            }

            // 4) move the compiled installer into the per-site full downloads folder
            $builtExe = base_path("deploy/desktop/build/dist-full-{$id}/Techsols-POS-{$slug}-Setup.exe");
            if (!is_file($builtExe)) {
                throw new \RuntimeException("Compiled installer not found at {$builtExe}");
            }
            // A complete single-file installer (engine + app + MariaDB + data) is ~200MB. An
            // 80MB floor catches a truncated compile so a partial installer is never shipped.
            if (filesize($builtExe) < 80 * 1024 * 1024) {
                throw new \RuntimeException('Installer is only ' . round(filesize($builtExe) / 1048576, 1) . ' MB — the compile was interrupted. Not shipping it.');
            }
            $destExe = "{$fullDir}/Techsols-POS-{$slug}-Setup.exe";
            @unlink($destExe);
            if (!@rename($builtExe, $destExe)) {
                copy($builtExe, $destExe);
                @unlink($builtExe);
            }
            @unlink($builtExe . '.done');

            $this->writeStatus($fullDir, [
                'state'   => 'ready',
                'kind'    => 'full',
                'slug'    => $slug,
                'company' => $id,
                'file'    => basename($destExe),
                'size'    => filesize($destExe),
                'size_mb' => round(filesize($destExe) / 1048576, 2),
                'at'      => now()->toIso8601String(),
            ]);
            $this->info("Single-file installer ready for company {$id}: {$destExe}");
            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->writeStatus($fullDir, ['state' => 'error', 'kind' => 'full', 'slug' => $slug, 'company' => $id, 'message' => $e->getMessage(), 'at' => now()->toIso8601String()]);
            $this->error('Installer build failed: ' . $e->getMessage());
            return self::FAILURE;
        }
    }

    private function mintToken(User $admin, int $id): string
    {
        try {
            return $admin->createToken('desktop-' . $id)->accessToken;
        } catch (\Throwable $e) {
            Artisan::call('passport:client', ['--personal' => true, '--name' => 'desktop', '--no-interaction' => true]);
            return $admin->createToken('desktop-' . $id)->accessToken;
        }
    }

    private function writeStatus(string $dir, array $data): void
    {
        file_put_contents($dir . '/status.json', json_encode($data, JSON_PRETTY_PRINT));
    }
}
