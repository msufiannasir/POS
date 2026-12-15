<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Symfony\Component\Process\Process;

/**
 * ONE-COMMAND "build + publish" for a site's desktop installer (Option 2).
 *
 * The live cloud is Linux and CANNOT compile a Windows .exe (that needs PowerShell + Inno
 * Setup). So the installer is built HERE (a Windows build box) pointed at PRODUCTION, then
 * uploaded to the live server, where the super-admin "Download" button serves it.
 *
 *   php artisan site:publish-installer {company}
 *
 * It does, in order:
 *   1. mint a PROD sync token (login API on the live site, so the install syncs to prod)
 *   2. pull a fresh PROD data seed  (ssh: site:export on prod  ->  scp the .sql down)
 *   3. build the single-file installer with build-site.ps1, -CloudUrl = the prod URL
 *   4. upload the .exe to prod  storage/app/desktop/full/{id}/  + mark the slot "ready"
 *
 * --no-build   : skip steps 1-3; just upload the installer already in dist-full-{id} (or --exe)
 * --exe=PATH   : publish this specific .exe (implies --no-build)
 *
 * SSH is non-interactive via your key (recommended: add your public key to the prod
 * authorized_keys once). Config (with sane prod defaults) comes from .env:
 *   PROD_URL, PROD_SSH_HOST, PROD_SSH_PORT, PROD_SSH_USER, PROD_REMOTE_APP,
 *   PROD_ADMIN_EMAIL, PROD_ADMIN_PASSWORD   (the last two only needed to mint the token)
 */
class PublishInstaller extends Command
{
    protected $signature = 'site:publish-installer
        {company : Company id}
        {--no-build : Upload the already-built installer; skip export+compile}
        {--exe= : Publish this specific .exe (implies --no-build)}';

    protected $description = 'Build a site installer pointed at production and publish it to the live server.';

    private string $prodUrl;
    private string $sshHost;
    private string $sshPort;
    private string $sshUser;
    private string $remoteApp;

    public function handle(): int
    {
        $this->prodUrl   = rtrim((string) env('PROD_URL', 'https://techsolspos.techsolsint.com'), '/');
        $this->sshHost   = (string) env('PROD_SSH_HOST', '156.67.215.205');
        $this->sshPort   = (string) env('PROD_SSH_PORT', '65002');
        $this->sshUser   = (string) env('PROD_SSH_USER', 'u758203212');
        $this->remoteApp = rtrim((string) env('PROD_REMOTE_APP', 'domains/techsolsint.com/public_html/techsolspos'), '/');

        $id = (int) $this->argument('company');

        $exe = (string) ($this->option('exe') ?: '');
        $noBuild = $this->option('no-build') || $exe !== '';

        try {
            // Company metadata comes from PROD (local and cloud company IDs differ — the id
            // argument is the PROD company id, which may not exist in the local DB at all).
            $meta = $this->prodMeta($id);
            $slug = $meta['slug'];

            if (!$noBuild) {
                if (stripos(PHP_OS, 'WIN') !== 0) {
                    $this->error('Building the installer needs a Windows host (PowerShell + Inno Setup). Run this on the Windows build box, or pass --exe= to publish a prebuilt file.');
                    return self::FAILURE;
                }
                $exe = $this->build($id, $slug, (bool) $meta['require_activation'], (int) $meta['desktop_db_port']);
            }

            if ($exe === '') {
                // default location produced by build-site.ps1
                $exe = base_path("deploy/desktop/build/dist-full-{$id}/Techsols-POS-{$slug}-Setup.exe");
            }
            if (!is_file($exe)) {
                $this->error("Installer not found: {$exe}");
                return self::FAILURE;
            }
            $bytes = filesize($exe);
            if ($bytes < 80 * 1024 * 1024) {
                $this->error('Installer is only ' . round($bytes / 1048576, 1) . ' MB — a complete single-file installer is ~200 MB. Refusing to publish a truncated build.');
                return self::FAILURE;
            }

            $this->publish($id, $slug, $exe, $bytes);

            $this->info("Published. The live Download button for '{$slug}' (company {$id}) now serves this installer.");
            $this->line("  {$this->prodUrl}  ->  Sites  ->  Install Desktop POS");
            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error('Publish failed: ' . $e->getMessage());
            return self::FAILURE;
        }
    }

    /**
     * Resolve a PROD company's installer metadata (slug, licensing flag, db port) via site:meta
     * over SSH. The {company} argument is the cloud company id — it may not exist locally, so we
     * must never read it from the local DB.
     */
    private function prodMeta(int $id): array
    {
        $out = $this->sshCapture("cd {$this->remoteApp} && php artisan site:meta {$id} -q");
        $lines = array_values(array_filter(array_map('trim', explode("\n", $out)), fn ($l) => $l !== ''));
        $json = json_decode(end($lines) ?: '', true);
        if (!is_array($json) || empty($json['slug'])) {
            throw new \RuntimeException("site:meta did not return valid metadata for company {$id}. Got: " . substr($out, 0, 200)
                . "\n(Is company {$id} present on production, and is site:meta deployed there?)");
        }
        return $json;
    }

    /** Steps 1-3: mint prod token, pull prod seed, compile a prod-pointed installer. Returns the .exe path. */
    private function build(int $id, string $slug, bool $requireKey, int $dbPort): string
    {
        $this->info("1/3  Minting a production sync token for company {$id} (its own admin)…");
        $token = $this->mintProdToken($id);

        $this->info("2/3  Pulling a fresh production data seed (ssh site:export → scp)…");
        $seed = $this->pullProdSeed($id);

        $this->info("3/3  Building the single-file installer (prod-pointed, ~12-17 min)…");
        // Prefer the port prod recorded; else let build-site.ps1 derive a stable per-site port.
        if ($dbPort <= 0) {
            $dbPort = 33000 + $id;
        }
        $ps1 = base_path('deploy/desktop/build-site.ps1');
        $args = [
            'powershell', '-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', $ps1,
            '-CompanyId', (string) $id, '-Slug', $slug, '-Token', $token,
            '-SeedFile', $seed, '-CloudUrl', $this->prodUrl, '-DbPort', (string) $dbPort,
            '-RequireKey', $requireKey ? '1' : '0',
        ];
        $proc = new Process($args);
        $proc->setTimeout(5400); // ~90 min: a slow-but-progressing LZMA compile is never killed
        $proc->run(function ($type, $buffer) { $this->getOutput()->write($buffer); });
        if (!$proc->isSuccessful()) {
            throw new \RuntimeException('build-site.ps1 failed (exit ' . $proc->getExitCode() . ')');
        }
        return base_path("deploy/desktop/build/dist-full-{$id}/Techsols-POS-{$slug}-Setup.exe");
    }

    /**
     * Mint the sync token ON PROD, scoped to THIS company's own admin (via site:mint-token over
     * SSH). Per-company scoping is what avoids the "crossed token" rejection — a global login
     * would tie every site's token to one company. Needs site:mint-token deployed on the server.
     */
    private function mintProdToken(int $id): string
    {
        $out = $this->sshCapture("cd {$this->remoteApp} && php artisan site:mint-token {$id} -q");
        // The command prints the raw token as its only line; guard against stray output.
        $lines = array_values(array_filter(array_map('trim', explode("\n", $out)), fn ($l) => $l !== ''));
        $token = end($lines) ?: '';
        if (strlen($token) < 40 || str_contains($token, ' ')) {
            throw new \RuntimeException("site:mint-token did not return a valid token for company {$id}. Got: " . substr($out, 0, 200));
        }
        return $token;
    }

    /** Run site:export on prod over ssh, then scp the .sql (+ .counts manifest) down. Returns local seed path. */
    private function pullProdSeed(int $id): string
    {
        $remoteSeed = "storage/app/desktop/build/site-{$id}.sql";
        $this->ssh("cd {$this->remoteApp} && php artisan site:export {$id} --out {$remoteSeed}");

        $localDir = base_path('deploy/desktop/build');
        @mkdir($localDir, 0775, true);
        $localSeed = $localDir . "/site-{$id}-prod.sql";
        $this->scpDown("{$this->remoteApp}/{$remoteSeed}", $localSeed);
        // .counts lets build-site.ps1 verify every table's row count after import.
        $this->scpDown("{$this->remoteApp}/{$remoteSeed}.counts", $localSeed . '.counts', true);

        if (!is_file($localSeed) || filesize($localSeed) < 1024) {
            throw new \RuntimeException('Production seed came back empty — export/scp failed.');
        }
        return $localSeed;
    }

    /** Step 4: upload the .exe to the live download slot and flip status.json to "ready" (atomic). */
    private function publish(int $id, string $slug, string $exe, int $bytes): void
    {
        $remoteDir = "{$this->remoteApp}/storage/app/desktop/full/{$id}";
        $exeName = basename($exe);
        $remoteRel = "storage/app/desktop/full/{$id}/{$exeName}.part";

        // Hash the EXACT bytes we built. After upload the server re-hashes what it RECEIVED and we
        // refuse to publish unless both the SHA-256 and the byte count match — so a truncated or
        // corrupted transfer (interrupted scp, a disk-full server) can never become a "ready"
        // download. The digest is also recorded in status.json so the panel / shopkeeper can verify
        // the file they downloaded is byte-for-byte the one we built.
        $this->info('Hashing the installer (SHA-256)…');
        $sha = strtolower(hash_file('sha256', $exe));

        $this->info("Uploading " . round($bytes / 1048576, 1) . " MB to the live server…");
        $this->ssh("mkdir -p {$remoteDir}");
        $this->scpUp($exe, "{$remoteDir}/{$exeName}.part");

        // Verify the uploaded bytes ON THE SERVER before anything is served. sha256sum + wc are
        // coreutils (always present on the Linux host) so this needs no extra tooling and no shell
        // quoting (the path is slug-sanitised, no spaces). A mismatch throws and LEAVES the .part in
        // place (never renamed into the served name), so the old working download is untouched.
        $this->info('Verifying the upload on the server…');
        $remote = $this->sshCapture("cd {$this->remoteApp} && sha256sum {$remoteRel} | cut -d' ' -f1 && wc -c < {$remoteRel}");
        $lines = array_values(array_filter(array_map('trim', explode("\n", $remote)), fn ($l) => $l !== ''));
        $remoteSha  = strtolower($lines[0] ?? '');
        $remoteSize = (int) ($lines[1] ?? 0);
        if ($remoteSha !== $sha || $remoteSize !== $bytes) {
            throw new \RuntimeException(
                "Upload integrity check FAILED — the server copy does not match the build:\n"
                . "  local : {$bytes} bytes  sha256 {$sha}\n"
                . "  server: {$remoteSize} bytes  sha256 {$remoteSha}\n"
                . "The partial upload was left as {$exeName}.part and NOT published. Re-run to retry."
            );
        }
        $this->info('  integrity OK — the server copy matches the build exactly.');

        // status.json marking the slot ready — written locally, uploaded, then renamed into place.
        $status = json_encode([
            'company' => $id,
            'kind'    => 'full',
            'state'   => 'ready',
            'slug'    => $slug,
            'file'    => $exeName,
            'size'    => $bytes,
            'size_mb' => round($bytes / 1048576, 2),
            'sha256'  => $sha,
            'at'      => now()->toIso8601String(),
        ], JSON_PRETTY_PRINT);
        $tmp = storage_path("app/desktop/full/{$id}/status.publish.json");
        @mkdir(dirname($tmp), 0775, true);
        file_put_contents($tmp, $status);
        $this->scpUp($tmp, "{$remoteDir}/status.json.part");
        @unlink($tmp);

        // Atomic swap on the server so a half-uploaded file is never served.
        $this->ssh("cd {$remoteDir} && mv -f " . escapeshellarg($exeName . '.part') . ' ' . escapeshellarg($exeName)
            . " && mv -f status.json.part status.json");
    }

    // ---- ssh/scp helpers (non-interactive via key; falls through to the agent/askpass) --------

    private function sshBase(): array
    {
        return [
            'ssh', '-p', $this->sshPort,
            '-o', 'StrictHostKeyChecking=accept-new',
            '-o', 'BatchMode=yes', // fail fast instead of hanging on a password prompt when no key
        ];
    }

    private function ssh(string $remoteCmd): void
    {
        $args = array_merge($this->sshBase(), ["{$this->sshUser}@{$this->sshHost}", $remoteCmd]);
        $this->runProc($args, "ssh: {$remoteCmd}");
    }

    /** Like ssh(), but returns the command's stdout (used to capture the minted token). */
    private function sshCapture(string $remoteCmd): string
    {
        $args = array_merge($this->sshBase(), ["{$this->sshUser}@{$this->sshHost}", $remoteCmd]);
        $proc = new Process($args);
        $proc->setTimeout(120);
        $proc->run();
        if (!$proc->isSuccessful()) {
            $err = trim($proc->getErrorOutput()) ?: trim($proc->getOutput());
            throw new \RuntimeException("ssh (capture) failed (exit {$proc->getExitCode()}). {$err}");
        }
        return $proc->getOutput();
    }

    private function scpUp(string $local, string $remoteRel): void
    {
        $args = ['scp', '-P', $this->sshPort, '-o', 'StrictHostKeyChecking=accept-new', '-o', 'BatchMode=yes',
            $local, "{$this->sshUser}@{$this->sshHost}:{$remoteRel}"];
        $this->runProc($args, "scp up: " . basename($local));
    }

    private function scpDown(string $remoteRel, string $local, bool $optional = false): void
    {
        $args = ['scp', '-P', $this->sshPort, '-o', 'StrictHostKeyChecking=accept-new', '-o', 'BatchMode=yes',
            "{$this->sshUser}@{$this->sshHost}:{$remoteRel}", $local];
        try {
            $this->runProc($args, "scp down: " . basename($local));
        } catch (\Throwable $e) {
            if (!$optional) {
                throw $e;
            }
            $this->warn('  (optional file not found, continuing: ' . basename($local) . ')');
        }
    }

    private function runProc(array $args, string $label): void
    {
        $proc = new Process($args);
        $proc->setTimeout(1800); // 30 min — generous for a ~200 MB upload on a slow link
        $proc->run(function ($type, $buffer) { $this->getOutput()->write($buffer); });
        if (!$proc->isSuccessful()) {
            $err = trim($proc->getErrorOutput()) ?: trim($proc->getOutput());
            throw new \RuntimeException("{$label} failed (exit {$proc->getExitCode()}). {$err}\n"
                . 'If this is a password/permission error, add your SSH public key to the prod authorized_keys so SSH is non-interactive.');
        }
    }
}
