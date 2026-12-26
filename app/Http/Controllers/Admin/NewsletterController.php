<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\NewsletterSubscriber;
use Illuminate\Http\Request;

class NewsletterController extends Controller
{
    public function index(Request $request)
    {
        $query = NewsletterSubscriber::query();
        if ($q = trim((string) $request->input('q'))) {
            $query->where('email', 'like', "%{$q}%");
        }

        return view('admin.newsletter', ['subscribers' => $query->latest()->paginate(30)->withQueryString()]);
    }

    public function export()
    {
        $rows = NewsletterSubscriber::query()->whereNull('unsubscribed_at')->orderBy('id')->get(['email', 'locale', 'consented_at']);
        $callback = function () use ($rows) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['email', 'locale', 'consented_at']);
            foreach ($rows as $row) {
                fputcsv($out, [$row->email, $row->locale, $row->consented_at?->toDateTimeString()]);
            }
            fclose($out);
        };

        return response()->streamDownload($callback, 'newsletter-subscribers.csv', ['Content-Type' => 'text/csv']);
    }
}
