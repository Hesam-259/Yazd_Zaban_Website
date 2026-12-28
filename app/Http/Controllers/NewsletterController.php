<?php

namespace App\Http\Controllers;

use App\Models\NewsletterSubscriber;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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
        $email = mb_strtolower(trim($data['email']));
        DB::transaction(function () use ($email, $request) {
            $subscriber = NewsletterSubscriber::query()->firstOrCreate(
                ['email' => $email],
                ['locale' => app()->getLocale(), 'token' => Str::random(48), 'consented_at' => now(), 'ip_address' => $request->ip()],
            );
            $changed = false;
            if ($subscriber->unsubscribed_at) {
                $subscriber->update(['unsubscribed_at' => null, 'consented_at' => now(), 'ip_address' => $request->ip()]);
                $changed = true;
            }
            if ($changed || $subscriber->wasRecentlyCreated) {
                DB::table('newsletter_consents')->insert([
                    'subscriber_id' => $subscriber->id,
                    'action' => 'subscribed',
                    'ip_address' => $request->ip(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });

        return back()->with('status', __('Saved.'));
    }

    /** GET only shows a confirmation page. Link scanners and previews do not change consent. */
    public function unsubscribeConfirm(string $token)
    {
        if (! feature_enabled('newsletter')) {
            abort(404);
        }
        $subscriber = NewsletterSubscriber::query()->where('token', $token)->firstOrFail();

        return view('newsletter.unsubscribe', ['token' => $subscriber->token, 'subscriber' => $subscriber]);
    }

    public function unsubscribe(Request $request, string $token)
    {
        if (! feature_enabled('newsletter')) {
            abort(404);
        }
        $subscriber = NewsletterSubscriber::query()->where('token', $token)->firstOrFail();
        if (! $subscriber->unsubscribed_at) {
            DB::transaction(function () use ($subscriber, $request) {
                $subscriber->update(['unsubscribed_at' => now()]);
                DB::table('newsletter_consents')->insert([
                    'subscriber_id' => $subscriber->id,
                    'action' => 'unsubscribed',
                    'ip_address' => $request->ip(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            });
        }

        return view('newsletter.unsubscribed');
    }
}
