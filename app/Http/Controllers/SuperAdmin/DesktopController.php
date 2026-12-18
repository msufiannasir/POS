<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;

/**
 * Serves the SPLIT desktop installer: one shared Engine (built once) + a tiny per-site Data
 * pack (built in seconds). A company installs the Engine once, then runs its Data pack, which
 * drops the site's seed + .env into the Engine and reseeds the bundled DB on next launch.
 *
 * Engine downloads:   storage/app/desktop/engine/{Elite-POS-Engine-Setup.exe, status.json}
 * Per-site downloads: storage/app/desktop/sites/{id}/{Elite-POS-{slug}-Data.exe, status.json}
 *
 * Super-admin endpoints:
 *   GET  desktop/engine/status | link ; POST desktop/engine/build ; GET desktop/download/engine
 *   GET  companies/{id}/desktop/status | link ; POST .../build ; GET desktop/download/{company}
 *
 * status.json state: not_built | building | ready | error. Large files are delivered via a
 * short-lived signed URL + native browser download, never buffered through axios/blob.
 *
 * Every "building" status is reconciled on read: a build killed mid-way (PC sleep, process
 * death) is either self-healed (a proven-complete, ".done"-marked artefact is promoted to
 * ready) or, once stale, flipped to "error" — so the UI never waits on "building" forever.
 */
class DesktopController extends Controller
{
    /** Max minutes an Engine build may stay "building" (one-time ~14 min solid compile). */
    private const ENGINE_STALE_MINUTES = 45;

    /** Max minutes a per-site Data pack build may stay "building" (it takes seconds). */
    private const SITE_STALE_MINUTES = 10;

    /** A complete Engine installer is ~200MB; below this it is a truncated compile. */
    private const MIN_ENGINE_BYTES = 80 * 1024 * 1024;

    /** A Data pack is tiny but never empty; this floor just catches a failed compile. */
    private const MIN_DATAPACK_BYTES = 50 * 1024;

    // ---- slot plumbing (a "slot" = a status dir + its build dir + artefact rules) ----------

    private function siteSlot(int $id): array
    {
        return [
            'statusDir' => storage_path("app/desktop/sites/{$id}"),
            'buildDir'  => base_path("deploy/desktop/build/dist-site-{$id}"),
            'glob'      => '*-Data.exe',
            'minBytes'  => self::MIN_DATAPACK_BYTES,
            'stale'     => self::SITE_STALE_MINUTES,
            'extra'     => ['company' => $id, 'kind' => 'datapack'],
        ];
    }

    private function engineSlot(): array
    {
        return [
            'statusDir' => storage_path('app/desktop/engine'),
            'buildDir'  => base_path('deploy/desktop/build/engine'),
            'glob'      => '*-Engine-Setup.exe',
            'minBytes'  => self::MIN_ENGINE_BYTES,
            'stale'     => self::ENGINE_STALE_MINUTES,
            'extra'     => ['kind' => 'engine'],
        ];
    }

    /**
     * SINGLE-FILE installer slot: one .exe per site carrying the engine + that site's data.
     * This is the "one download per site" model — no separate engine step. ~200MB, ~12 min
     * compile, so it reuses the engine's generous size floor + stale window.
     */
    private function fullSlot(int $id): array
    {
        return [
            'statusDir' => storage_path("app/desktop/full/{$id}"),
            'buildDir'  => base_path("deploy/desktop/build/dist-full-{$id}"),
            'glob'      => '*-Setup.exe',
            'minBytes'  => self::MIN_ENGINE_BYTES,
            'stale'     => self::ENGINE_STALE_MINUTES,
            'extra'     => ['company' => $id, 'kind' => 'full'],
        ];
    }

    private function readStatus(array $slot): array
    {
        $f = $slot['statusDir'] . '/status.json';
        if (is_file($f)) {
            $d = json_decode((string) file_get_contents($f), true);
            if (is_array($d)) {
                return $d;
            }
        }
        return ['state' => 'not_built'];
    }

    private function writeStatus(array $slot, array $data): void
    {
        @mkdir($slot['statusDir'], 0775, true);
        file_put_contents($slot['statusDir'] . '/status.json', json_encode($data, JSON_PRETTY_PRINT));
    }

    /** Resolve a possibly-stale "building" status: self-heal a finished build, else expire it. */
    private function reconcile(array $slot): array
    {
        $st = $this->readStatus($slot);
        if (($st['state'] ?? '') !== 'building') {
            return $st;
        }

        $promoted = $this->promoteStrandedBuild($slot, $st);
        if ($promoted !== null) {
            return $promoted;
        }

        $startedAt = !empty($st['at']) ? strtotime((string) $st['at']) : 0;
        if ($startedAt > 0 && (time() - $startedAt) > $slot['stale'] * 60) {
            $st = array_merge($slot['extra'], [
                'state'   => 'error',
                'slug'    => $st['slug'] ?? null,
                'message' => 'The previous build did not finish (it was interrupted). Please try again.',
                'at'      => now()->toIso8601String(),
            ]);
            $this->writeStatus($slot, $st);
        }

        return $st;
    }

    /** Move a proven-complete (".done"-marked) stranded artefact into downloads; null if none. */
    private function promoteStrandedBuild(array $slot, array $st): ?array
    {
        foreach (glob($slot['buildDir'] . '/' . $slot['glob']) ?: [] as $exe) {
            // No ".done" marker => the compile never finished writing => do NOT trust it.
            if (!is_file($exe . '.done') || filesize($exe) < $slot['minBytes']) {
                continue;
            }
            $dest = $slot['statusDir'] . '/' . basename($exe);
            @mkdir($slot['statusDir'], 0775, true);
            @unlink($dest);
            if (!@rename($exe, $dest) && !@copy($exe, $dest)) {
                continue;
            }
            @unlink($exe);
            @unlink($exe . '.done');

            $ready = array_merge($slot['extra'], [
                'state'     => 'ready',
                'slug'      => $st['slug'] ?? null,
                'file'      => basename($dest),
                'size'      => filesize($dest),
                'size_mb'   => round(filesize($dest) / 1048576, 2),
                // Record the digest so a locally-recovered artefact is also verifiable on download,
                // exactly like one published through site:publish-installer.
                'sha256'    => strtolower(hash_file('sha256', $dest)),
                'at'        => now()->toIso8601String(),
                'recovered' => true,
            ]);
            $this->writeStatus($slot, $ready);
            return $ready;
        }

        return null;
    }

    /** Absolute path to the ready artefact in a slot, or null. */
    private function artefactPath(array $slot): ?string
    {
        $st = $this->readStatus($slot);
        if (($st['state'] ?? '') === 'ready' && !empty($st['file'])) {
            $p = $slot['statusDir'] . '/' . $st['file'];
            if (is_file($p)) {
                return $p;
            }
        }
        foreach (glob($slot['statusDir'] . '/*.exe') ?: [] as $g) {
            return $g;
        }
        return null;
    }

    /**
     * Stream a slot's ready artefact with integrity headers. response()->download() already sets
     * Content-Length (so a browser can tell a truncated download from a complete one); we add the
     * published SHA-256 as X-Installer-SHA256 so support / the shopkeeper can verify the file is
     * byte-for-byte the build. The digest comes from status.json (null-safe for older artefacts).
     */
    private function downloadArtefact(array $slot, string $path, string $missing)
    {
        $st = $this->readStatus($slot);
        $headers = ['Content-Type' => 'application/octet-stream'];
        if (!empty($st['sha256'])) {
            $headers['X-Installer-SHA256'] = $st['sha256'];
        }
        return response()->download($path, basename($path), $headers);
    }

    private function linkResponse(array $slot, string $downloadRoute, array $routeParams, string $noun)
    {
        $this->reconcile($slot);
        $path = $this->artefactPath($slot);
        if (!$path) {
            $st = $this->readStatus($slot);
            $state = $st['state'] ?? 'not_built';
            $message = "No {$noun} has been built yet.";
            if ($state === 'building') {
                $message = "The {$noun} is being prepared. Please check back shortly.";
            } elseif ($state === 'error') {
                $message = $st['message'] ?? "The last {$noun} build failed. Please try again.";
            } elseif ($state === 'windows_only') {
                $message = $st['message'] ?? "This {$noun} is built on the Windows machine.";
            }
            return response()->json(['ready' => false, 'state' => $state, 'message' => $message, 'cmd' => $st['cmd'] ?? null], 200);
        }

        $url = URL::temporarySignedRoute($downloadRoute, now()->addMinutes(30), $routeParams, false);

        // Surface the published size + SHA-256 so the panel can show them and a shopkeeper can
        // confirm their downloaded file is byte-for-byte the one we built (guards against a
        // truncated browser download). sha256 is null for artefacts published before this existed.
        $st = $this->readStatus($slot);

        return response()->json([
            'ready'    => true,
            'state'    => 'ready',
            'url'      => $url,
            'filename' => basename($path),
            'size'     => filesize($path),
            'size_mb'  => round(filesize($path) / 1048576, 2),
            'sha256'   => $st['sha256'] ?? null,
        ]);
    }

    // ---- per-site Data pack endpoints ------------------------------------------------------

    /** GET companies/{id}/desktop/status */
    public function status(Request $request, $id)
    {
        $slot = $this->siteSlot((int) $id);
        $st = $this->reconcile($slot);
        $st['ready'] = $this->artefactPath($slot) !== null;
        return response()->json($st);
    }

    /** GET companies/{id}/desktop/link */
    public function link(Request $request, $id)
    {
        $id = (int) $id;
        return $this->linkResponse($this->siteSlot($id), 'desktop.download', ['company' => $id], 'data pack');
    }

    /** POST companies/{id}/desktop/build */
    public function build(Request $request, $id)
    {
        $id = (int) $id;
        $slot = $this->siteSlot($id);
        @mkdir($slot['statusDir'], 0775, true);

        $force = $request->boolean('force');
        $st = $this->reconcile($slot);
        if (($st['state'] ?? '') === 'building') {
            return response()->json(['state' => 'building', 'message' => 'A build is already in progress.']);
        }
        // ?force=1 rebuilds even when a pack already exists — used to REGENERATE a stale pack
        // (e.g. after the site's data changed) so the download always reflects the latest data.
        if (!$force && ($st['state'] ?? '') === 'ready' && $this->artefactPath($slot) !== null) {
            return response()->json(['state' => 'ready', 'message' => 'The data pack is already built and ready to download.']);
        }

        \App\Support\DesktopBuilder::queue($id);

        return response()->json(['state' => 'building', 'message' => 'Preparing this site\'s data pack — ready in moments.']);
    }

    /** GET desktop/download/{company} — PUBLIC but signature-gated; streams the data pack. */
    public function download(Request $request, $company)
    {
        $slot = $this->siteSlot((int) $company);
        $path = $this->artefactPath($slot);
        if (!$path) {
            abort(404, 'Data pack not available.');
        }
        return $this->downloadArtefact($slot, $path, 'Data pack not available.');
    }

    // ---- shared Engine endpoints -----------------------------------------------------------

    /** GET desktop/engine/status */
    public function engineStatus(Request $request)
    {
        $slot = $this->engineSlot();
        $st = $this->reconcile($slot);
        $st['ready'] = $this->artefactPath($slot) !== null;
        return response()->json($st);
    }

    /** GET desktop/engine/link */
    public function engineLink(Request $request)
    {
        return $this->linkResponse($this->engineSlot(), 'desktop.download.engine', [], 'engine installer');
    }

    /** POST desktop/engine/build — build the shared engine once (detached, ~14 min). */
    public function buildEngine(Request $request)
    {
        $slot = $this->engineSlot();
        @mkdir($slot['statusDir'], 0775, true);

        $force = $request->boolean('force');
        $st = $this->reconcile($slot);
        if (($st['state'] ?? '') === 'building') {
            return response()->json(['state' => 'building', 'message' => 'The engine is already being built.']);
        }
        // ?force=1 rebuilds even when the engine already exists — used to REGENERATE the engine
        // after the app code changes (new features/fixes) so fresh installs carry the latest.
        if (!$force && ($st['state'] ?? '') === 'ready' && $this->artefactPath($slot) !== null) {
            return response()->json(['state' => 'ready', 'message' => 'The engine is already built and ready to download.']);
        }

        \App\Support\DesktopBuilder::queueEngine();

        return response()->json(['state' => 'building', 'message' => 'Building the engine — this one-time step takes ~15 minutes.']);
    }

    /** GET desktop/download/engine — PUBLIC but signature-gated; streams the engine installer. */
    public function downloadEngine(Request $request)
    {
        $slot = $this->engineSlot();
        $path = $this->artefactPath($slot);
        if (!$path) {
            abort(404, 'Engine installer not available.');
        }
        return $this->downloadArtefact($slot, $path, 'Engine installer not available.');
    }

    // ---- SINGLE-FILE (full) installer endpoints — one download per site --------------------

    /** GET companies/{id}/desktop/full/status */
    public function fullStatus(Request $request, $id)
    {
        $id = (int) $id;
        $slot = $this->fullSlot($id);
        $st = $this->reconcile($slot);
        $ready = $this->artefactPath($slot) !== null;

        if ($ready) {
            // A real installer is present in the slot (published from the Windows build box via
            // site:publish-installer). Report it as READY even if status.json was later clobbered
            // to "windows_only" by a fullBuild() on this Linux host — otherwise the live Download
            // button vanishes for a shop that already has a working installer. Self-heal the
            // on-disk status so the panel (which keys off state) shows Download, not the build hint.
            if (($st['state'] ?? '') !== 'ready') {
                $p = $this->artefactPath($slot);
                $st = array_merge($slot['extra'], [
                    'state'   => 'ready',
                    'slug'    => $st['slug'] ?? null,
                    'file'    => basename($p),
                    'size'    => filesize($p),
                    'size_mb' => round(filesize($p) / 1048576, 2),
                    'sha256'  => $st['sha256'] ?? null,
                    'at'      => $st['at'] ?? now()->toIso8601String(),
                ]);
                $this->writeStatus($slot, $st);
            }
        } elseif (($st['state'] ?? '') !== 'ready' && stripos(PHP_OS, 'WIN') !== 0) {
            // On the Linux cloud a site with no published installer can ONLY be built on the Windows
            // build machine — present that clearly instead of a stale "building"/"error" status
            // (which looked like a failure and re-triggered a doomed build).
            $st = array_merge($st, \App\Support\DesktopBuilder::windowsOnlyStatus($id));
        }

        $st['ready'] = $ready;
        return response()->json($st);
    }

    /** GET companies/{id}/desktop/full/link */
    public function fullLink(Request $request, $id)
    {
        $id = (int) $id;
        return $this->linkResponse($this->fullSlot($id), 'desktop.download.full', ['company' => $id], 'installer');
    }

    /** POST companies/{id}/desktop/full/build — build the one-file installer (detached, ~12 min). */
    public function fullBuild(Request $request, $id)
    {
        $id = (int) $id;
        $slot = $this->fullSlot($id);
        @mkdir($slot['statusDir'], 0775, true);

        $force = $request->boolean('force');
        $st = $this->reconcile($slot);
        if (($st['state'] ?? '') === 'building') {
            return response()->json(['state' => 'building', 'message' => 'A build is already in progress.']);
        }
        // ?force=1 rebuilds even when ready — REGENERATE after the site's data/app changed.
        if (!$force && ($st['state'] ?? '') === 'ready' && $this->artefactPath($slot) !== null) {
            return response()->json(['state' => 'ready', 'message' => 'The installer is already built and ready to download.']);
        }

        // Building a Windows .exe needs PowerShell + Inno Setup. The live cloud is Linux, so a
        // build here can never finish — it would sit on "building" until it goes stale and errors.
        // Instead fail fast with guidance: the installer is compiled on the Windows build machine
        // and uploaded here, then this very panel serves it as a download.
        if (stripos(PHP_OS, 'WIN') !== 0) {
            // CRITICAL: if an installer was already published for this site (from the Windows build
            // box), NEVER overwrite its ready status with "windows_only" — even on a force rebuild.
            // Doing so made the live Download button disappear after a successful publish. A rebuild
            // request on Linux is a no-op by necessity; keep serving the existing installer.
            if ($this->artefactPath($slot) !== null) {
                $cur = $this->readStatus($slot);
                if (($cur['state'] ?? '') !== 'ready') {
                    $cur['state'] = 'ready';
                    $this->writeStatus($slot, $cur);
                }
                return response()->json(array_merge($cur, [
                    'state'   => 'ready',
                    'ready'   => true,
                    'message' => 'The installer is already built and ready to download. (Rebuild a new one on the Windows build machine: ' . $slot['extra']['company'] . ')',
                ]), 200);
            }
            $wo = array_merge($slot['extra'], \App\Support\DesktopBuilder::windowsOnlyStatus($id), [
                'slug' => $st['slug'] ?? null,
            ]);
            $this->writeStatus($slot, $wo);
            return response()->json($wo, 200);
        }

        \App\Support\DesktopBuilder::queueFull($id);

        return response()->json(['state' => 'building', 'message' => 'Building this site\'s installer — this takes about 12 minutes.']);
    }

    /** GET desktop/download/full/{company} — PUBLIC but signature-gated; streams the installer. */
    public function downloadFull(Request $request, $company)
    {
        $slot = $this->fullSlot((int) $company);
        $path = $this->artefactPath($slot);
        if (!$path) {
            abort(404, 'Installer not available.');
        }
        return $this->downloadArtefact($slot, $path, 'Installer not available.');
    }
}
