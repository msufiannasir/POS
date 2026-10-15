<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Symfony\Component\Process\Process;

/**
 * Install ANY site's Data pack onto this desktop PC as a new, independently-switchable site —
 * the generic engine behind multi-site (N sites on one PC). Each site lives in its OWN database
 * on the bundled MariaDB and its own env snapshot under %APPDATA%\ElitePOS\sites\<slug>.env, so
 * installing a second/third/… site never touches an existing site's data (local sales safe).
 *
 *   php artisan site:install-pack <dir>   (dir = a datapack folder: .env + data-seed.sql)
 *
 * The pack's .env carries SITE_SLUG + a UNIQUE DB_DATABASE (build-datapack.ps1 sets site_<id>).
 * Idempotent: a site already registered is NOT re-seeded (preserves its local sales); pass
 * --force to re-import. Desktop-only. The first site installed becomes the active one.
 */
class SiteInstallPack extends Command
{
    protected $signature = 'site:install-pack {dir : Path to the datapack folder} {--force : Re-import even if already installed}';
    protected $description = 'Install a site Data pack as a new switchable site (multi-site).';

    public function handle(): int
    {
        if (config('sync.role') !== 'desktop') {
            $this->error('site:install-pack only applies to a desktop install.');
            return self::FAILURE;
        }

        $dir = rtrim($this->argument('dir'), '\\/');
        $packEnv = $dir . DIRECTORY_SEPARATOR . '.env';
        $seed    = $dir . DIRECTORY_SEPARATOR . 'data-seed.sql';
        if (!is_file($packEnv)) {
            $this->error("No .env in pack folder: {$dir}");
            return self::FAILURE;
        }

        $env  = $this->parseEnv($packEnv);
        $slug = $env['SITE_SLUG'] ?? ($env['DB_DATABASE'] ?? '');
        // Multi-site target DB = SITE_DB (unique per site). Packs default DB_DATABASE to elite_pos
        // so a plain single-site install works; here we install additional sites into their own DB.
        $db   = $env['SITE_DB'] ?? ($env['DB_DATABASE'] ?? '');
        if ($slug === '' || $db === '') {
            $this->error('Pack .env missing SITE_SLUG / SITE_DB.');
            return self::FAILURE;
        }

        $root     = rtrim((string) getenv('APPDATA'), '\\/') . DIRECTORY_SEPARATOR . 'ElitePOS';
        $sitesDir = $root . DIRECTORY_SEPARATOR . 'sites';
        @mkdir($sitesDir, 0775, true);
        $siteEnv  = $sitesDir . DIRECTORY_SEPARATOR . $slug . '.env';

        $install = dirname(base_path());
        $bin     = $install . DIRECTORY_SEPARATOR . 'mariadb' . DIRECTORY_SEPARATOR . 'bin';
        $mysql   = $bin . DIRECTORY_SEPARATOR . 'mysql.exe';
        $dumpexe = $bin . DIRECTORY_SEPARATOR . 'mysqldump.exe';
        if (!is_file($mysql)) {
            $this->error('Bundled MariaDB client not found — not a desktop bundle.');
            return self::FAILURE;
        }
        $port     = (int) (config('database.connections.' . config('database.default') . '.port') ?: 3309);
        $sourceDb = (string) config('database.connections.' . config('database.default') . '.database'); // an already-seeded site = schema source

        $alreadyInstalled = is_file($siteEnv) && $this->dbExists($mysql, $port, $db);
        if ($alreadyInstalled && !$this->option('force')) {
            // Just (re)register the env; never re-import a live site's data.
            $this->writeSiteEnv($packEnv, $siteEnv, $db);
            $this->info("Site '{$slug}' already installed — env refreshed, data kept.");
            $this->ensureCurrent($root, $slug);
            return self::SUCCESS;
        }

        $this->line("Installing site '{$slug}' into database '{$db}' …");

        // 1) fresh database
        $this->runSql($mysql, $port, null, "DROP DATABASE IF EXISTS `{$db}`; CREATE DATABASE `{$db}` CHARACTER SET utf8mb4;");

        // 2) schema — copy from an existing seeded site DB (fast, always current)
        if ($sourceDb !== '' && $this->dbExists($mysql, $port, $sourceDb)) {
            $schema = tempnam(sys_get_temp_dir(), 'schema') . '.sql';
            $this->dumpTo([$dumpexe, '--no-defaults', '-h127.0.0.1', '-P' . $port, '-uroot', '--no-data', $sourceDb], $schema);
            $this->importFile($mysql, $port, $db, $schema);
            @unlink($schema);
        } else {
            $this->warn('No existing site to copy schema from — run migrations into ' . $db . ' manually if empty.');
        }

        // 3) data
        if (is_file($seed)) {
            $this->importFile($mysql, $port, $db, $seed);
        }

        // 4) desktop id-offset so rows created here never collide with cloud ids
        $this->runSql($mysql, $port, $db, 'ALTER TABLE products AUTO_INCREMENT=2000000000; ALTER TABLE clients AUTO_INCREMENT=2000000000; ALTER TABLE providers AUTO_INCREMENT=2000000000; ALTER TABLE categories AUTO_INCREMENT=2000000000; ALTER TABLE brands AUTO_INCREMENT=2000000000; ALTER TABLE units AUTO_INCREMENT=2000000000;');

        // 5) register the site's env (pointing at its OWN database, NOT the pack default
        //    elite_pos) + make it current if it's the first. Using writeSiteEnv here — not a
        //    raw copy — is essential: the pack ships DB_DATABASE=elite_pos for single-site
        //    installs, but a 2nd/3rd site must resolve to its own site_<id> DB or site:switch
        //    would open the wrong company's data.
        $this->writeSiteEnv($packEnv, $siteEnv, $db);
        $this->ensureCurrent($root, $slug);

        $this->info("Site '{$slug}' installed. Switch to it with:  php artisan site:switch {$slug}");
        return self::SUCCESS;
    }

    private function ensureCurrent(string $root, string $slug): void
    {
        $cur = $root . DIRECTORY_SEPARATOR . 'current_site.txt';
        if (!is_file($cur) || trim((string) @file_get_contents($cur)) === '') {
            @file_put_contents($cur, $slug);
        }
    }

    /** Register a site's env pointing at its OWN database (pack defaults DB_DATABASE to elite_pos). */
    private function writeSiteEnv(string $packEnv, string $siteEnv, string $db): void
    {
        $c = (string) @file_get_contents($packEnv);
        if (preg_match('/^DB_DATABASE=/m', $c)) {
            $c = preg_replace('/^DB_DATABASE=.*/m', 'DB_DATABASE=' . $db, $c);
        } else {
            $c = rtrim($c) . "\r\nDB_DATABASE=" . $db . "\r\n";
        }
        @file_put_contents($siteEnv, $c);
    }

    private function parseEnv(string $file): array
    {
        $out = [];
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
                continue;
            }
            [$k, $v] = explode('=', $line, 2);
            $out[trim($k)] = trim($v);
        }
        return $out;
    }

    private function dbExists(string $mysql, int $port, string $db): bool
    {
        $p = new Process([$mysql, '--no-defaults', '-h127.0.0.1', '-P' . $port, '-uroot', '-N', '-e',
            "SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='{$db}'"]);
        $p->run();
        return trim($p->getOutput()) !== '';
    }

    private function runSql(string $mysql, int $port, ?string $db, string $sql): void
    {
        $cmd = [$mysql, '--no-defaults', '-h127.0.0.1', '-P' . $port, '-uroot', '--max-allowed-packet=512M'];
        if ($db !== null) { $cmd[] = $db; }
        $cmd[] = '-e';
        $cmd[] = $sql;
        (new Process($cmd))->setTimeout(300)->run();
    }

    private function importFile(string $mysql, int $port, string $db, string $file): void
    {
        $p = Process::fromShellCommandline(
            sprintf('"%s" --no-defaults -h127.0.0.1 -P%d -uroot --max-allowed-packet=512M %s < "%s"', $mysql, $port, $db, $file)
        );
        $p->setTimeout(600)->run();
    }

    private function dumpTo(array $cmd, string $toFile): void
    {
        $p = new Process($cmd);
        $p->setTimeout(600)->run();
        @file_put_contents($toFile, $p->getOutput());
    }
}
