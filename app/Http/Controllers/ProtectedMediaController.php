<?php

namespace App\Http\Controllers;

use App\Services\ProtectedMediaService;
use Illuminate\Http\Request;

class ProtectedMediaController extends Controller
{
    public function __construct(private ProtectedMediaService $media) {}

    public function show(Request $request, string $type, int $id, string $field)
    {
        [$model, $value, $mime, $allowPublicFallback] = $this->media->resolve($request, $type, $id, $field);
        abort_if($this->media->isExternal($value), 404);
        $path = $this->media->normalizePath($value);
        abort_unless($path, 404);

        return $this->media->stream($path, $mime, basename($path), $allowPublicFallback, $request);
    }
}
