<?php

namespace App\Http\Controllers\Student;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    public function index(Request $request)
    {
        return view('student.notifications', [
            'notifications' => $request->user()->notifications()->latest()->paginate(20),
        ]);
    }

    public function read(Request $request, string $id)
    {
        $notification = $request->user()->notifications()->where('id', $id)->firstOrFail();
        $notification->markAsRead();

        $url = $notification->data['url'] ?? null;
        $safeUrl = route('notifications.index');
        if (is_string($url) && $url !== '') {
            $parts = parse_url($url);
            $host = $parts['host'] ?? null;
            $scheme = $parts['scheme'] ?? null;
            if ($host === null && $scheme === null && str_starts_with($url, '/') && ! str_starts_with($url, '//')) {
                $safeUrl = $url;
            } elseif ($host !== null && $host === $request->getHost() && in_array($scheme, ['http', 'https'], true)) {
                $safeUrl = $url;
            }
        }

        return redirect()->to($safeUrl);
    }

    public function readAll(Request $request)
    {
        // One scoped bulk update instead of loading every unread notification into memory.
        $request->user()->unreadNotifications()->update(['read_at' => now()]);

        return back()->with('status', __('Saved.'));
    }
}
