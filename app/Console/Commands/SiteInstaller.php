<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

/**
 * Build ONE company's tiny desktop DATA PACK and place it in the per-site downloads folder,
 * so the super-admin Download button can serve a ready file. The data pack carries only the
 * site's seed + .env; it plugs into the shared Engine (see engine:build) that's installed once
 * per PC — so this builds in SECONDS, not the ~15 min a full installer used to take.
 *
 *   storage/app/desktop/sites/{id}/Elite-POS-{slug}-Data.exe   (the data pack, ~2MB)
 *   storage/app/desktop/sites/{id}/status.json                 ({state, slug, size, at})
 *
 * status.json state: building | ready | error. The Download UI polls it.
 *
 * Orchestrates: site:export (seed) -> mint the site's sync token -> build-datapack.ps1
 * (stage + compile). Callers run this DETACHED (see DesktopController@build).
 *
 * WINDOWS ONLY (needs PowerShell + Inno Setup). On a non-Windows host it records an error.
 */
class SiteInstaller extends Command
{
    protected $signature = 'site:installer {company : Company id} {--skip-compile : Stage only, no .exe}';
    protected $description = 'Build a company\'s desktop data pack into the per-site downloads folder.';

    public function handle(): int
    {
        $id = (int) $this->argument('company');
        $co = DB::table('companies')->where('id', $id)->first();
        if (!$co) {
            $this->error("Company {$id} not found.");
            return self::FAILURE;
        }

        $slug = preg_replace('/[^a-z0-9\-]/i', '', (string) ($co->slug ?? '')) ?: ('site' . $id);
        $sitesDir = storage_path("app/desktop/sites/{$id}");
        @mkdir($sitesDir, 0775, true);

        $this->writeStatus($sitesDir, ['state' => 'building', 'slug' => $slug, 'company' => $id, 'at' => now()->toIso8601String()]);

        if (stripos(PHP_OS, 'WIN') !== 0) {
            $this->writeStatus($sitesDir, ['state' => 'error', 'slug' => $slug, 'company' => $id, 'message' => 'Installer build requires a Windows host with Inno Setup.', 'at' => now()->toIso8601String()]);
            $this->error('Not a Windows host - cannot build the installer here.');
            return self::FAILURE;
        }

        try {
            // 1) the site's admin + a Passport token for cloud sync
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

            // 3) build the tiny DATA PACK via build-datapack.ps1 (seconds — no engine recompile)
            $ps1 = base_path('deploy/desktop/build-datapack.ps1');
            $cloud = rtrim(config('app.url'), '/');
            $args = [
                'powershell', '-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', $ps1,
                '-CompanyId', (string) $id, '-Slug', $slug, '-Token', $token,
                '-SeedFile', $seed, '-CloudUrl', $cloud,
            ];
            if ($this->option('skip-compile')) {
                $args[] = '-SkipCompile';
            }
            $proc = new Process($args);
            $proc->setTimeout(600); // a data pack is a few MB — seconds, not minutes
            $proc->run(function ($type, $buffer) { $this->getOutput()->write($buffer); });
            if (!$proc->isSuccessful()) {
                throw new \RuntimeException('build-datapack.ps1 failed (exit ' . $proc->getExitCode() . ')');
            }

            if ($this->option('skip-compile')) {
                $this->writeStatus($sitesDir, ['state' => 'assembled', 'slug' => $slug, 'company' => $id, 'at' => now()->toIso8601String()]);
                $this->info("Staged (no compile) for company {$id}.");
                return self::SUCCESS;
            }

            // 4) move the compiled data pack into the per-site downloads folder
            $builtExe = base_path("deploy/desktop/build/dist-site-{$id}/Elite-POS-{$slug}-Data.exe");
            if (!is_file($builtExe)) {
                throw new \RuntimeException("Compiled data pack not found at {$builtExe}");
            }
            // A data pack is tiny but never empty; this floor just catches a totally failed
            // compile (completeness is really proven by build-datapack.ps1's .done marker).
            if (filesize($builtExe) < 50 * 1024) {
                throw new \RuntimeException('Data pack is only ' . filesize($builtExe) . ' bytes — the compile failed. Not shipping it.');
            }
            $destExe = "{$sitesDir}/Elite-POS-{$slug}-Data.exe";
            @unlink($destExe);
            if (!@rename($builtExe, $destExe)) {
                copy($builtExe, $destExe);
                @unlink($builtExe);
            }
            @unlink($builtExe . '.done'); // the recovery marker has done its job

            $this->writeStatus($sitesDir, [
                'state'   => 'ready',
                'kind'    => 'datapack',
                'slug'    => $slug,
                'company' => $id,
                'file'    => basename($destExe),
                'size'    => filesize($destExe),
                'size_mb' => round(filesize($destExe) / 1048576, 2),
                'at'      => now()->toIso8601String(),
            ]);
            $this->info("Data pack ready for company {$id}: {$destExe}");
            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->writeStatus($sitesDir, ['state' => 'error', 'slug' => $slug, 'company' => $id, 'message' => $e->getMessage(), 'at' => now()->toIso8601String()]);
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
