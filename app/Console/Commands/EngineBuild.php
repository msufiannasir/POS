<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Symfony\Component\Process\Process;

/**
 * Build the SHARED desktop Engine installer ONCE (Elite-POS-Engine-Setup.exe) and place it in
 * the engine downloads folder, so the super-admin can offer it as the one-time install every
 * site's data pack plugs into.
 *
 *   storage/app/desktop/engine/Elite-POS-Engine-Setup.exe   (the installer)
 *   storage/app/desktop/engine/status.json                  ({state, size, at})
 *
 * The ~200MB solid-LZMA2 compile takes ~14 min, so callers run this DETACHED (see
 * DesktopController@buildEngine). Windows-only (needs PowerShell + Inno Setup).
 */
class EngineBuild extends Command
{
    protected $signature = 'engine:build {--skip-compile : Assemble only, no .exe}';
    protected $description = 'Build the shared desktop Engine installer into the engine downloads folder.';

    public function handle(): int
    {
        $dir = storage_path('app/desktop/engine');
        @mkdir($dir, 0775, true);
        $this->writeStatus($dir, ['state' => 'building', 'at' => now()->toIso8601String()]);

        if (stripos(PHP_OS, 'WIN') !== 0) {
            $this->writeStatus($dir, ['state' => 'error', 'message' => 'Engine build requires a Windows host with Inno Setup.', 'at' => now()->toIso8601String()]);
            $this->error('Not a Windows host - cannot build the engine here.');
            return self::FAILURE;
        }

        try {
            $ps1 = base_path('deploy/desktop/build-engine.ps1');
            $args = ['powershell', '-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', $ps1];
            if ($this->option('skip-compile')) {
                $args[] = '-SkipCompile';
            }
            $proc = new Process($args);
            $proc->setTimeout(2400); // up to 40 min for the one-time solid LZMA2 compile
            $proc->run(function ($type, $buffer) { $this->getOutput()->write($buffer); });
            if (!$proc->isSuccessful()) {
                throw new \RuntimeException('build-engine.ps1 failed (exit ' . $proc->getExitCode() . ')');
            }

            if ($this->option('skip-compile')) {
                $this->writeStatus($dir, ['state' => 'assembled', 'at' => now()->toIso8601String()]);
                $this->info('Engine assembled (no compile).');
                return self::SUCCESS;
            }

            $builtExe = base_path('deploy/desktop/build/engine/Elite-POS-Engine-Setup.exe');
            if (!is_file($builtExe)) {
                throw new \RuntimeException("Compiled engine not found at {$builtExe}");
            }
            if (filesize($builtExe) < 80 * 1024 * 1024) {
                throw new \RuntimeException('Engine installer is only ' . round(filesize($builtExe) / 1048576) . ' MB — the compile was interrupted. Not shipping a partial file.');
            }
            $destExe = "{$dir}/Elite-POS-Engine-Setup.exe";
            @unlink($destExe);
            if (!@rename($builtExe, $destExe)) {
                copy($builtExe, $destExe);
                @unlink($builtExe);
            }
            @unlink($builtExe . '.done');

            $this->writeStatus($dir, [
                'state'   => 'ready',
                'file'    => basename($destExe),
                'size'    => filesize($destExe),
                'size_mb' => round(filesize($destExe) / 1048576),
                'at'      => now()->toIso8601String(),
            ]);
            $this->info("Engine installer ready: {$destExe}");
            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->writeStatus($dir, ['state' => 'error', 'message' => $e->getMessage(), 'at' => now()->toIso8601String()]);
            $this->error('Engine build failed: ' . $e->getMessage());
            return self::FAILURE;
        }
    }

    private function writeStatus(string $dir, array $data): void
    {
        file_put_contents($dir . '/status.json', json_encode($data, JSON_PRETTY_PRINT));
    }
}
