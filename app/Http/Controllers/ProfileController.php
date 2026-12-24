<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProfileUpdateRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Redirect;
use Illuminate\View\View;

class ProfileController extends Controller
{
    /**
     * Display the user's profile form.
     */
    public function edit(Request $request): View
    {
        return view('profile.edit', [
            'user' => $request->user(),
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $request->user()->fill($request->validated());

        if ($request->user()->isDirty('email')) {
            $request->user()->email_verified_at = null;
        }

        $request->user()->save();

        return Redirect::route('profile.edit')->with('status', 'profile-updated');
    }

    /**
     * Delete the user's account.
     */
    public function destroy(Request $request): RedirectResponse
    {
        $request->validateWithBag('userDeletion', [
            'password' => ['required', 'current_password'],
        ]);

        $user = $request->user();

        Auth::logout();

        $user->delete();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return Redirect::to('/');
    }

    /**
     * Update the user's electronic signature.
     */
    public function updateSignature(Request $request): RedirectResponse
    {
        $request->validate([
            'signature_data' => ['nullable', 'string', 'starts_with:data:image/png;base64,'],
            'signature_file' => ['nullable', 'file', 'mimes:png', 'max:2048'],
        ]);

        if (!$request->input('signature_data') && !$request->hasFile('signature_file')) {
            return back()->withErrors(['signature_data' => 'กรุณาวาดลายเซ็นต์ หรืออัปโหลดไฟล์ลายเซ็นต์ (.png)']);
        }

        $user = $request->user();

        // Decode and check the drawn signature BEFORE anything is deleted. The
        // old file used to go first, so a rejected payload left the user with
        // signature_path pointing at a file that no longer existed.
        $drawnBytes = null;
        if (! $request->hasFile('signature_file')) {
            $imageParts = explode(';base64,', (string) $request->input('signature_data'));
            $drawnBytes = base64_decode($imageParts[1] ?? '', true);

            // The data URI only CLAIMS to be a PNG; nothing checked that the
            // bytes behind it were one, so any payload could be written into
            // the webroot under a .png name. Check the signature itself.
            if ($drawnBytes === false || ! str_starts_with($drawnBytes, "\x89PNG\r\n\x1a\n")) {
                return back()->withErrors([
                    'signature_data' => 'ไฟล์ลายเซ็นต์ไม่ถูกต้อง กรุณาวาดใหม่ หรืออัปโหลดไฟล์ .png',
                ]);
            }
        }

        // Delete old signature if exists
        if ($user->signature_path && \Illuminate\Support\Facades\Storage::disk('public')->exists($user->signature_path)) {
            \Illuminate\Support\Facades\Storage::disk('public')->delete($user->signature_path);
        }

        if ($request->hasFile('signature_file')) {
            $file = $request->file('signature_file');

            // The extension is ours to decide, never the client's. "mimes:png"
            // above checks the file's CONTENT, so a real PNG sent under the name
            // "pwn.html" passed and used to be stored as .html - and this folder
            // is served straight out of the webroot, so Apache handed it back as
            // text/html and any <script> hidden in the image's bytes ran on our
            // own origin. Laravel blocks .php itself; .html, .htm and .svg were
            // the way through. The content is a PNG, so the name says .png.
            $fileName = 'signature_' . $user->id . '_' . time() . '.png';
            $path = $file->storeAs('signatures', $fileName, 'public');
        } else {
            // Already decoded and checked above.
            $fileName = 'signature_' . $user->id . '_' . time() . '.png';
            $path = 'signatures/' . $fileName;

            \Illuminate\Support\Facades\Storage::disk('public')->put($path, $drawnBytes);
        }

        $user->signature_path = $path;
        $user->save();

        return Redirect::route('profile.edit')->with('status', 'signature-updated');
    }

    /**
     * Delete the user's electronic signature.
     */
    public function destroySignature(Request $request): RedirectResponse
    {
        $user = $request->user();

        if ($user->signature_path && \Illuminate\Support\Facades\Storage::disk('public')->exists($user->signature_path)) {
            \Illuminate\Support\Facades\Storage::disk('public')->delete($user->signature_path);
        }

        $user->signature_path = null;
        $user->save();

        return Redirect::route('profile.edit')->with('status', 'signature-deleted');
    }
}
