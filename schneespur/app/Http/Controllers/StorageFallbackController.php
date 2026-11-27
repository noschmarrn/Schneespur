<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ServesStoredFiles;
use App\Services\Storage\MediaAccessRegistry;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\WhitespacePathNormalizer;
use Symfony\Component\HttpFoundation\Response;

class StorageFallbackController extends Controller
{
    use ServesStoredFiles;

    public function __invoke(string $path, MediaAccessRegistry $access): Response
    {
        // This controller exists for hosts where the storage symlink could not
        // be created. It must not become the way around the media gate: it has
        // no signature check and no authorisation, so anything MediaController
        // protects has to be refused here outright (M018/S04).
        // Flysystem normalises "\", "." and "..". Only a path that already is
        // canonical may pass, so the prefix check judges what is actually read.
        try {
            $canonical = (new WhitespacePathNormalizer)->normalizePath($path);
        } catch (\Throwable) {
            abort(404);
        }
        if ($canonical !== $path || str_contains($path, "\0")) {
            abort(404);
        }

        foreach ($access->prefixes() as $protected) {
            if (str_starts_with($path, $protected)) {
                abort(404);
            }
        }

        // Nur der öffentliche Speicher: genau den sollte der fehlende Symlink
        // zeigen. Private Dateien (auch Module ohne registrierten Präfix)
        // kommen hier nie heraus (Audit 2026-11).
        $contents = Storage::disk('public')->exists($path) ? Storage::disk('public')->get($path) : null;

        if ($contents === null) {
            abort(404);
        }

        return $this->fileResponse($contents, $path, 'public, max-age=604800');
    }
}
