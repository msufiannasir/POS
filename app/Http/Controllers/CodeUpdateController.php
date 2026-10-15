<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;

/**
 * DESKTOP CODE SELF-UPDATER — cloud side (Milestone 1: code-only, no DB migration).
 *
 * Lets an installed desktop site update its APPLICATION CODE from the cloud without reinstalling
 * the 207MB engine. The cloud (role=cloud) PUBLISHES a signed, immutable release package; a desktop
 * install reads the signed MANIFEST and DOWNLOADS the package over a short-lived signed URL, then
 * applies it on relaunch (see the `code:update` command + launch.bat).
 *
 * Security (Milestone 1):
 *   - publish() is SUPER-ADMIN ONLY (same gate as the desktop-build / site-purge controllers).
 *   - the manifest is SIGNED with a publisher PRIVATE key (RSA, SHA-256) that lives ONLY on the
 *     cloud; the desktop verifies with the bundled PUBLIC key. SHA-256 proves the zip is intact;
 *     the signature proves WHO published it.
 *   - artifacts are IMMUTABLE per version under storage/app/code-updates/{version}/; the `current`
 *     pointer is flipped only AFTER the written artifact is re-read + re-validated.
 *
 * Milestone 1 ships a CODE-ONLY tree (no vendor/, no storage, no .env, no engine binaries); the
 * apply carries vendor/.env/storage/oauth-keys over from the old tree. Milestone 2 adds the DB
 * dump/migrate/recovery; this controller stays code-only until then.
 */
class CodeUpdateController extends Controller
{
    /** Where immutable published releases live (cloud). */
    private function releasesDir(): string
    {
        return storage_path('app/code-updates');
    }

    /** Keypair dir — PRIVATE key is cloud-only; PUBLIC key is also copied into the app so the
     *  desktop (which ships this same storage path) can verify. */
    private function keyDir(): string
    {
        return storage_path('app/code-update');
    }

    /** Lazily generate the publisher RSA keypair if missing (dev/local). In production the private
     *  key is injected as a secret and this no-ops. Returns [privatePem, publicPem]. */
    private function ensureKeypair(): array
    {
        $dir = $this->keyDir();
        @mkdir($dir, 0775, true);
        $priv = $dir . '/publisher-private.key';
        $pub  = $dir . '/publisher-public.key';

        if (!is_file($priv) || !is_file($pub)) {
            // Windows/XAMPP PHP often has no default openssl.cnf, which makes openssl_pkey_new()
            // return false. Write a minimal cnf next to the keys and point at it explicitly.
            $cnf = $dir . '/openssl.cnf';
            if (!is_file($cnf)) {
                file_put_contents($cnf, "[req]\ndistinguished_name = dn\n[dn]\n");
            }
            $conf = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'config' => $cnf];
            $res = openssl_pkey_new($conf);
            if ($res === false) {
                throw new \RuntimeException('openssl_pkey_new failed: ' . (openssl_error_string() ?: 'unknown') . ' (openssl.cnf missing?)');
            }
            openssl_pkey_export($res, $privPem, null, $conf);
            $pubPem = openssl_pkey_get_details($res)['key'];
            file_put_contents($priv, $privPem);
            file_put_contents($pub, $pubPem);
        }

        return [file_get_contents($priv), file_get_contents($pub)];
    }

    /** Canonical string that gets signed — order + fields are fixed so the desktop rebuilds it identically. */
    private function canonical(array $m): string
    {
        return implode('|', [$m['version'], $m['sha256'], $m['size'], $m['published_at']]);
    }

    /**
     * POST /api/super-admin/code/publish  — SUPER-ADMIN ONLY.
     * Build a code-only package of the current source, sign it, write an immutable artifact, and
     * flip the `current` pointer only after re-validating what was written.
     */
    public function publish(Request $request)
    {
        // Super-admin gate (this route is already behind the super_admin middleware; double-check).
        $user = $request->user('api');
        if (!$user || !$user->is_super_admin) {
            return response()->json(['message' => 'Only the platform super-admin can publish updates.'], 403);
        }

        $version   = trim((string) $request->input('version', ''));
        $changelog = trim((string) $request->input('changelog', ''));
        if (!preg_match('/^\d+\.\d+\.\d+$/', $version)) {
            return response()->json(['message' => 'Version must be semver (e.g. 4.0.9).'], 422);
        }
        if ($this->cmpVersion($version, trim((string) @file_get_contents(base_path('version.txt')))) <= 0) {
            return response()->json(['message' => 'New version must be greater than the current ' . trim((string) @file_get_contents(base_path('version.txt'))) . '.'], 422);
        }

        @set_time_limit(600);
        @ini_set('memory_limit', '1024M');

        [$privPem] = $this->ensureKeypair();

        $verDir = $this->releasesDir() . '/' . $version;
        // A COMPLETE prior publish (has a manifest.json) is immutable. A leftover dir from a FAILED
        // build has no manifest — it is not a real release, so clear it and let this version retry
        // (otherwise a single failed publish would permanently block its own version number).
        if (is_dir($verDir)) {
            if (is_file($verDir . '/manifest.json')) {
                return response()->json(['message' => "Version {$version} already published (artifacts are immutable)."], 422);
            }
            $this->rrmdir($verDir);
        }
        @mkdir($verDir, 0775, true);

        // 1) build the code-only package zip
        $zipPath = $verDir . '/package.zip';
        try {
            $built = $this->buildPackage($zipPath, $version);
        } catch (\Throwable $e) {
            $built = 'exception: ' . $e->getMessage();
        }
        if ($built !== true) {
            $this->rrmdir($verDir);   // drop the partial dir so the same version can be retried
            return response()->json(['message' => 'Package build failed: ' . $built], 500);
        }

        // 2) integrity + signature
        $sha256 = hash_file('sha256', $zipPath);
        $size   = filesize($zipPath);
        $manifest = [
            'version'      => $version,
            'sha256'       => $sha256,
            'size'         => $size,
            'changelog'    => $changelog,
            'published_at' => now()->toIso8601String(),
            'kind'         => 'code-only',
        ];
        openssl_sign($this->canonical($manifest), $sig, $privPem, OPENSSL_ALGO_SHA256);
        $manifest['signature'] = base64_encode($sig);

        file_put_contents($verDir . '/manifest.json', json_encode($manifest, JSON_PRETTY_PRINT));

        // 3) re-read + re-validate BEFORE flipping `current` (a half/failed publish must not advance it)
        $check = json_decode((string) @file_get_contents($verDir . '/manifest.json'), true);
        if (!is_array($check) || ($check['sha256'] ?? '') !== hash_file('sha256', $zipPath)) {
            return response()->json(['message' => 'Post-write validation failed — current pointer NOT advanced.'], 500);
        }
        file_put_contents($this->releasesDir() . '/current.txt', $version);

        return response()->json(['message' => "Published {$version}.", 'manifest' => $manifest]);
    }

    /**
     * GET /api/super-admin/code/publish-info — super-admin: current state for the Publish page.
     * Returns the running code version, the last published version, and a suggested next version
     * (patch-bump of whichever is higher) so the UI can pre-fill a valid "greater" version.
     */
    public function publishInfo(Request $request)
    {
        $user = $request->user('api');
        if (!$user || !$user->is_super_admin) {
            return response()->json(['message' => 'Only the platform super-admin can view this.'], 403);
        }

        $code      = trim((string) @file_get_contents(base_path('version.txt')));
        $published = trim((string) @file_get_contents($this->releasesDir() . '/current.txt'));

        // suggested next = patch-bump of the higher of (code, published)
        $base = ($this->cmpVersion($published ?: '0.0.0', $code ?: '0.0.0') > 0) ? $published : $code;
        $parts = array_map('intval', array_pad(explode('.', $base ?: '0.0.0'), 3, 0));
        $parts[2]++;
        $suggested = implode('.', $parts);

        $publishedAt = null;
        if ($published !== '') {
            $m = json_decode((string) @file_get_contents($this->releasesDir() . '/' . $published . '/manifest.json'), true);
            if (is_array($m)) $publishedAt = $m['published_at'] ?? null;
        }

        return response()->json([
            'code_version'      => $code ?: null,
            'published_version' => $published ?: null,
            'published_at'      => $publishedAt,
            'suggested_version' => $suggested,
        ]);
    }

    /** GET /api/code/manifest — token-auth; returns the signed manifest for the `current` release. */
    public function manifest(Request $request)
    {
        $cur = trim((string) @file_get_contents($this->releasesDir() . '/current.txt'));
        if ($cur === '') {
            return response()->json(['published' => false, 'message' => 'No update has been published.'], 200);
        }
        $m = json_decode((string) @file_get_contents($this->releasesDir() . '/' . $cur . '/manifest.json'), true);
        if (!is_array($m)) {
            return response()->json(['published' => false], 200);
        }
        $m['published'] = true;
        $m['download']  = URL::temporarySignedRoute('code.download', now()->addMinutes(30), ['version' => $cur], false);
        return response()->json($m);
    }

    /** GET /api/code/download/{version} — PUBLIC but signature-gated; streams the immutable zip. */
    public function download(Request $request, $version)
    {
        if (!preg_match('/^\d+\.\d+\.\d+$/', (string) $version)) {
            abort(404);
        }
        $zip = $this->releasesDir() . '/' . $version . '/package.zip';
        if (!is_file($zip)) {
            abort(404, 'Release package not found.');
        }
        return response()->download($zip, "techsols-pos-{$version}.zip", ['Content-Type' => 'application/zip']);
    }

    // ---- DESKTOP-side endpoints (the SPA calls these on the LOCAL server) --------------------

    /** GET /api/code/update-status — desktop: is a newer SIGNED release available on the cloud? */
    public function updateStatus(Request $request)
    {
        if (config('sync.role') !== 'desktop') {
            return response()->json(['available' => false, 'role' => 'cloud']);
        }
        $base  = rtrim((string) config('sync.base_url'), '/');
        $token = (string) config('sync.token');
        $local = trim((string) @file_get_contents(base_path('version.txt')));
        if ($base === '' || $token === '') {
            return response()->json(['available' => false, 'local' => $local]);
        }
        try {
            $resp = \Illuminate\Support\Facades\Http::withToken($token)->acceptJson()->timeout(10)->get($base . '/api/code/manifest');
        } catch (\Throwable $e) {
            return response()->json(['available' => false, 'local' => $local, 'offline' => true]);
        }
        if (!$resp->successful()) {
            return response()->json(['available' => false, 'local' => $local]);
        }
        $m = (array) $resp->json();
        if (empty($m['published'])) {
            return response()->json(['available' => false, 'local' => $local]);
        }
        // verify signature with the bundled public key (never trust an unsigned/forged manifest)
        $pubPath = storage_path('app/code-update/publisher-public.key');
        $canonical = implode('|', [$m['version'] ?? '', $m['sha256'] ?? '', $m['size'] ?? '', $m['published_at'] ?? '']);
        $trusted = is_file($pubPath) && openssl_verify($canonical, base64_decode((string) ($m['signature'] ?? '')), file_get_contents($pubPath), OPENSSL_ALGO_SHA256) === 1;
        if (!$trusted) {
            return response()->json(['available' => false, 'local' => $local, 'untrusted' => true]);
        }
        return response()->json([
            'available' => $this->cmpVersion((string) $m['version'], $local) > 0,
            'local'     => $local,
            'version'   => $m['version'] ?? null,
            'changelog' => $m['changelog'] ?? '',
            'size_mb'   => round(((int) ($m['size'] ?? 0)) / 1048576, 1),
            'staged'    => $this->isStaged(),
        ]);
    }

    /** POST /api/code/update-download — desktop: download + verify + stage the update (code:update). */
    public function triggerDownload(Request $request)
    {
        if (config('sync.role') !== 'desktop') {
            return response()->json(['ok' => false, 'message' => 'Not a desktop install.'], 400);
        }
        \Illuminate\Support\Facades\Artisan::call('code:update');
        $out = trim(\Illuminate\Support\Facades\Artisan::output());
        $staged = $this->isStaged();
        return response()->json([
            'ok'      => $staged,
            'staged'  => $staged,
            'message' => $staged ? 'Update downloaded — restart the app to apply.' : 'Update could not be staged.',
            'output'  => $out,
        ]);
    }

    /** True when a verified update is staged + flagged for the next relaunch. */
    private function isStaged(): bool
    {
        $appdir = rtrim((string) getenv('APPDATA'), '\\/') . DIRECTORY_SEPARATOR . basename(dirname(base_path()));
        return is_file($appdir . DIRECTORY_SEPARATOR . 'update-staging' . DIRECTORY_SEPARATOR . 'update.flag');
    }

    // ------------------------------------------------------------------------------------------

    /** Build a CODE-ONLY package zip of the current source tree, minus install/engine/secret paths. */
    private function buildPackage(string $zipPath, string $version): bool|string
    {
        $root = base_path();
        $zip = new \ZipArchive();
        if ($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            return 'cannot create zip';
        }

        // INCLUDE list: only what the app needs at runtime ships (relative to base_path,
        // forward-slash; trailing "/" = directory prefix). Everything else — docs, plans, Vue
        // source (resources/src: the compiled bundle is in public/js), backups, SQL dumps, stray
        // .env copies, logs — never leaves the server. vendor/.env/storage are carried over from
        // the old tree on apply, so they are not listed.
        $include = [
            'app/', 'bootstrap/', 'config/', 'database/', 'Modules/', 'public/', 'resources/views/', 'routes/',
            'artisan', 'composer.json', 'server.php', 'modules_statuses.json',
            // launcher template: rendered by DesktopLauncher, since OTA can't replace launch.bat itself
            'deploy/desktop/launch.bat', 'deploy/desktop/launch.vbs',
        ];
        // ...and inside those, never ship these (backup copies, env copies, notes, logs, dumps).
        $exclude = ['bootstrap/cache/'];
        $junk = '/(\.bak|\.orig$|\.md$|\.log$|\.sql$|\.stackdump$|^\.env|^yarn\.lock$)/i';

        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        $matches = static function (string $rel, array $list): bool {
            foreach ($list as $p) {
                if (str_ends_with($p, '/') ? str_starts_with($rel . '/', $p) : $rel === $p) {
                    return true;
                }
            }
            return false;
        };
        $count = 0;
        foreach ($it as $file) {
            $abs = $file->getPathname();
            $rel = str_replace('\\', '/', ltrim(substr($abs, strlen($root)), '\\/'));
            if ($rel === '') {
                continue;
            }
            // Keep a path inside an included entry, or a directory that is a parent of one
            // (e.g. "resources" for "resources/views/"). Junk is matched on every path segment.
            $wanted = $matches($rel, $include)
                || ($file->isDir() && array_filter($include, fn ($p) => str_starts_with($p, $rel . '/')));
            if (!$wanted || $matches($rel, $exclude)
                || array_filter(explode('/', $rel), fn ($seg) => preg_match($junk, $seg))) {
                continue;
            }
            if ($file->isDir()) {
                $zip->addEmptyDir($rel);
            } else {
                // Read the bytes NOW instead of letting ZipArchive::addFile() defer the open until
                // close(). addFile() only stores a path and opens it during close(); if that file is
                // locked, rewritten or removed in the meantime (e.g. webpack churning
                // public/js/bundle during a build), close() aborts the ENTIRE archive with
                // "Can't open file: No such file or directory" and the whole publish fails. Reading
                // immediately removes that race — a transient/unreadable file is skipped, not fatal.
                $data = @file_get_contents($abs);
                if ($data === false) {
                    continue;
                }
                $zip->addFromString($rel, $data);
                $count++;
            }
        }
        // Stamp the target version into the package so the applied tree reports the new version.
        $zip->addFromString('version.txt', $version);
        if ($zip->close() !== true) {
            return 'zip close failed';
        }

        return $count > 0 ? true : 'no files added';
    }

    /** semver compare: >0 if a>b, 0 if equal, <0 if a<b. */
    private function cmpVersion(string $a, string $b): int
    {
        $pa = array_map('intval', explode('.', $a . '.0.0'));
        $pb = array_map('intval', explode('.', $b . '.0.0'));
        for ($i = 0; $i < 3; $i++) {
            if (($pa[$i] ?? 0) !== ($pb[$i] ?? 0)) {
                return ($pa[$i] ?? 0) <=> ($pb[$i] ?? 0);
            }
        }
        return 0;
    }

    /** Recursively delete a directory (used to clear a partial/failed release dir). */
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
