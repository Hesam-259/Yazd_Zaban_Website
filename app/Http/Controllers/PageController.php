<?php

namespace App\Http\Controllers;

use App\Models\ContactMessage;
use App\Models\Faq;
use App\Models\Page;
use Illuminate\Http\Request;

class PageController extends Controller
{
    public function show(string $slug)
    {
        $page = Page::query()->where('slug', $slug)->where('is_published', true)->firstOrFail();

        return view('pages.show', compact('page'));
    }

    public function about()
    {
        return $this->show('about');
    }

    public function contact()
    {
        return view('pages.contact');
    }

    public function contactStore(Request $request)
    {
        // Simple honeypot: bots fill hidden fields.
        if ($request->filled('website')) {
            return redirect()->route('contact')->with('status', __('Your message is recorded. We will reply by email or phone.'));
        }
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['nullable', 'email', 'max:190', 'required_without:phone'],
            'phone' => ['nullable', 'string', 'max:20', 'required_without:email'],
            'subject' => ['required', 'string', 'max:190'],
            'message' => ['required', 'string', 'max:5000'],
        ]);
        ContactMessage::create($data);

        return redirect()->route('contact')->with('status', __('Your message is recorded. We will reply by email or phone.'));
    }

    public function faq()
    {
        $faqs = Faq::query()->where('is_published', true)->orderBy('position')->get()->groupBy('category');

        return view('pages.faq', compact('faqs'));
    }
}
