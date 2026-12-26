<?php

namespace App\Http\Controllers\Student;

use App\Http\Controllers\Controller;
use App\Services\MediaService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

class ProfileController extends Controller
{
    public function edit(Request $request)
    {
        return view('student.profile', ['user' => $request->user()]);
    }

    public function update(Request $request, MediaService $media)
    {
        $user = $request->user();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['nullable', 'email', 'max:190', Rule::unique('users', 'email')->ignore($user->id)],
            'phone' => ['nullable', 'string', 'max:20', 'regex:/^09\d{9}$/', Rule::unique('users', 'phone')->ignore($user->id)],
            'locale' => ['required', 'in:fa,en'],
            'theme' => ['required', 'in:light,dark,brand,system'],
            'cefr_level' => ['nullable', 'in:'.implode(',', config('yazd.levels'))],
            'headline' => ['nullable', 'string', 'max:150'],
            'bio' => ['nullable', 'string', 'max:1500'],
            'notify_email' => ['nullable', 'boolean'],
            'avatar' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
        ]);
        unset($data['avatar']);
        $data['notification_preferences'] = ['email' => (bool) ($request->input('notify_email') ?? false)];
        if ($request->hasFile('avatar')) {
            try {
                $asset = $media->store($request->file('avatar'), $user, ['image'], 'public', $user->name);
                $data['avatar_path'] = $asset->path;
            } catch (RuntimeException $e) {
                return back()->withErrors(['avatar' => $e->getMessage()]);
            }
        }
        $user->update($data);
        $request->session()->put('locale', $data['locale']);
        $request->session()->put('theme', $data['theme']);

        return back()->with('status', __('Saved.'));
    }
}
