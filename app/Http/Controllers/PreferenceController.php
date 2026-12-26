<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

class PreferenceController extends Controller
{
    public function theme(Request $request)
    {
        $data = $request->validate(['theme' => ['required', 'in:light,dark,brand,system']]);
        $request->session()->put('theme', $data['theme']);
        if ($request->user()) {
            $request->user()->update(['theme' => $data['theme']]);
        }
        if ($request->expectsJson()) {
            return response()->json(['theme' => $data['theme']]);
        }

        return back();
    }

    public function locale(Request $request, string $locale)
    {
        abort_unless(in_array($locale, ['fa', 'en'], true), 404);
        $request->session()->put('locale', $locale);
        if ($request->user()) {
            $request->user()->update(['locale' => $locale]);
        }

        return back();
    }
}
