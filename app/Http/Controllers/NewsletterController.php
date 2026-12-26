<?php

namespace App\Http\Controllers;

use App\Models\NewsletterSubscriber;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class NewsletterController extends Controller
{
    public function subscribe(Request $request)
    {
        if (! feature_enabled('newsletter')) {
            abort(404);
        }
        $data = $request->validate([
            'email' => ['required', 'email', 'max:190'],
            'consent' => ['accepted'],
        ]);
        $subscriber = NewsletterSubscriber::query()->firstOrCreate(
            ['email' => mb_strtolower($data['email'])],
            ['locale' => app()->getLocale(), 'token' => Str::random(48), 'consented_at' => now(), 'ip_address' => $request->ip()],
        );
        if ($subscriber->unsubscribed_at && $data['consent']) {
            $subscriber->update(['unsubscribed_at' => null, 'consented_at' => now()]);
        }

        return back()->with('status', __('Saved.'));
    }

    public function unsubscribe(string $token)
    {
        $subscriber = NewsletterSubscriber::query()->where('token', $token)->firstOrFail();
        if (! $subscriber->unsubscribed_at) {
            $subscriber->update(['unsubscribed_at' => now()]);
        }

        return view('newsletter.unsubscribed');
    }
}
