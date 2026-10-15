<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\BaseController;
use Illuminate\Http\Request;
use Intervention\Image\ImageManagerStatic as Image;

/**
 * Platform branding (super-admin only).
 *
 * Lets the platform super-admin replace the three PLATFORM-level images from the
 * frontend instead of editing files on the server:
 *   • avatar  → public/images/avatar/no_avatar.png  (default user avatar / top-right icon)
 *   • logo    → public/images/logo.png              (login / app loader / PWA icon)
 *   • favicon → public/images/favicon.ico + /favicon.ico (browser-tab icon)
 *
 * Per-company logos are NOT touched here — those stay in Settings → System Settings.
 * Guarded by the `super_admin` middleware on the route group.
 */
class BrandingController extends BaseController
{
    /** Allowed source extensions for an upload. */
    private const EXTS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'];

    /** type => target public path (relative to public/). */
    private function targets(): array
    {
        return [
            'avatar'  => 'images/avatar/no_avatar.png',
            'logo'    => 'images/logo.png',
            'favicon' => 'images/favicon.ico', // + a copy to /favicon.ico
        ];
    }

    /** Return the current branding images + a cache-busting version (file mtime). */
    public function get()
    {
        abort_unless(optional(auth()->user())->is_super_admin, 403);

        $out = [];
        foreach ($this->targets() as $type => $rel) {
            $abs = public_path($rel);
            $out[$type] = [
                'url'     => '/' . $rel,
                'exists'  => is_file($abs),
                'version' => is_file($abs) ? filemtime($abs) : 0,
            ];
        }

        return $this->sendResponse($out, 'Branding loaded');
    }

    /** Upload/replace one branding image. */
    public function upload(Request $request)
    {
        abort_unless(optional(auth()->user())->is_super_admin, 403);

        $type = (string) $request->input('type');
        abort_unless(array_key_exists($type, $this->targets()), 422, 'Unknown branding type.');

        abort_unless($request->hasFile('image'), 422, 'No image uploaded.');
        $image = $request->file('image');
        abort_unless(
            $image->isValid() && in_array(strtolower($image->getClientOriginalExtension()), self::EXTS, true),
            422,
            'Invalid image file. Allowed: ' . implode(', ', self::EXTS) . '.'
        );
        // Generous 2 MB cap (images are downscaled below anyway).
        abort_if($image->getSize() > 2048 * 1024, 422, 'Image too large. Max 2 MB.');

        $rel = $this->targets()[$type];
        $abs = public_path($rel);
        $this->backup($abs);

        if ($type === 'favicon') {
            $this->makeIco($image->getRealPath(), $abs, [16, 32, 48]);
            // Also drop a copy at the web root (browsers request /favicon.ico by default).
            @copy($abs, public_path('favicon.ico'));
        } elseif ($type === 'logo') {
            // Login / loader / PWA icon — keep aspect, cap at 512, never upscale.
            $img = Image::make($image->getRealPath());
            $img->resize(512, 512, function ($c) { $c->aspectRatio(); $c->upsize(); });
            $img->save($abs); // PNG (destination extension)
        } else { // avatar
            $img = Image::make($image->getRealPath());
            $img->resize(256, 256, function ($c) { $c->aspectRatio(); $c->upsize(); });
            $img->save($abs);
        }

        // Bump the service-worker cache so every browser re-fetches the new image
        // (these files are served under fixed URLs and are cache-first in the SW).
        $this->bumpServiceWorker();

        return $this->sendResponse([
            'type'    => $type,
            'url'     => '/' . $rel,
            'version' => @filemtime($abs) ?: time(),
        ], ucfirst($type) . ' updated');
    }

    /** Copy the existing file to a timestamped backup before overwriting. */
    private function backup(string $abs): void
    {
        if (!is_file($abs)) {
            return;
        }
        $dir = public_path('images/_branding_uploads');
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $name = pathinfo($abs, PATHINFO_FILENAME) . '_' . date('Ymd_His') . '.' . pathinfo($abs, PATHINFO_EXTENSION);
        @copy($abs, $dir . DIRECTORY_SEPARATOR . $name);
    }

    /** Build a real multi-size .ico (PNG frames) from any source image via GD. */
    private function makeIco(string $srcPath, string $destPath, array $sizes): void
    {
        $frames = [];
        foreach ($sizes as $s) {
            $canvas = Image::make($srcPath)
                ->resize($s, $s, function ($c) { $c->aspectRatio(); $c->upsize(); })
                ->resizeCanvas($s, $s, 'center', false, [255, 255, 255, 0]); // pad to square, transparent
            $frames[] = ['size' => $s, 'data' => (string) $canvas->encode('png')];
        }

        $count  = count($frames);
        $ico    = pack('vvv', 0, 1, $count);         // ICONDIR
        $offset = 6 + 16 * $count;
        foreach ($frames as $f) {
            $wh  = $f['size'] >= 256 ? 0 : $f['size'];
            $len = strlen($f['data']);
            $ico .= pack('CCCC', $wh, $wh, 0, 0) . pack('vv', 1, 32) . pack('VV', $len, $offset);
            $offset += $len;
        }
        foreach ($frames as $f) {
            $ico .= $f['data'];
        }
        file_put_contents($destPath, $ico);
    }

    /** Rewrite the CACHE constant in public/sw.js with a fresh stamp. */
    private function bumpServiceWorker(): void
    {
        $sw = public_path('sw.js');
        if (!is_file($sw) || !is_writable($sw)) {
            return;
        }
        $js    = file_get_contents($sw);
        $stamp = 'elitepos-shell-' . substr(md5(uniqid('brand', true)), 0, 16);
        $new   = preg_replace('/const CACHE = "elitepos-shell-[a-z0-9]+";/', 'const CACHE = "' . $stamp . '";', $js, 1);
        if ($new && $new !== $js) {
            @file_put_contents($sw, $new);
        }
    }
}
