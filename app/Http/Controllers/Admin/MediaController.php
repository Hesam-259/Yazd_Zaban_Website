<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\MediaAsset;
use App\Services\AuditService;
use App\Services\MediaService;
use Illuminate\Http\Request;
use RuntimeException;

class MediaController extends Controller
{
    public function __construct(private MediaService $media) {}

    public function index(Request $request)
    {
        $query = MediaAsset::query()->with('user');
        if ($q = trim((string) $request->input('q'))) {
            $query->where(fn ($b) => $b->where('original_name', 'like', "%{$q}%")->orWhere('title', 'like', "%{$q}%"));
        }
        if ($type = $request->input('type')) {
            $query->where('mime_type', 'like', $type.'/%');
        }

        return view('admin.media.index', ['assets' => $query->latest()->paginate(18)->withQueryString()]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'file' => ['required', 'file', 'max:'.(int) config('yazd.uploads.max_kb', 10240)],
            'group' => ['required', 'in:image,audio,document,video'],
            'alt_text' => ['nullable', 'string', 'max:255'],
        ]);
        try {
            $asset = $this->media->store($request->file('file'), $request->user(), [$data['group']], 'public', $data['alt_text'] ?? null);
        } catch (RuntimeException $e) {
            return back()->withErrors(['file' => $e->getMessage()]);
        }
        AuditService::log('admin.media.upload', $asset, ['filename' => $asset->filename]);

        return back()->with('status', __('Saved.').' '.$asset->filename);
    }

    public function destroy(MediaAsset $asset)
    {
        try {
            $this->media->delete($asset);
        } catch (RuntimeException $e) {
            return back()->withErrors(['media' => $e->getMessage()]);
        }
        AuditService::log('admin.media.delete', $asset, ['filename' => $asset->filename]);

        return back()->with('status', __('Saved.'));
    }
}
