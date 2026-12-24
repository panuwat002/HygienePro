<?php

/**
 * The signature upload writes a file into storage/app/public, which Apache
 * serves straight from the webroot under the app's own origin. What the file
 * is CALLED therefore decides what the browser does with it.
 *
 * Two holes, found 24 Dec 2026:
 *
 *   1. The stored name took its extension from the name the client sent,
 *      while "mimes:png" validates the file's CONTENT. A genuine PNG
 *      uploaded as "pwn.html" passed validation and landed as .html, which
 *      Apache serves as text/html - so a <script> buried in the image's bytes
 *      ran on the app's origin and could take the viewer's session. Laravel's
 *      own guard blocks .php and friends, so this was XSS rather than RCE,
 *      but .html, .htm and .svg all went through.
 *
 *   2. The draw-it-yourself branch base64-decoded whatever arrived and wrote
 *      the bytes out under a .png name without ever checking they were a PNG.
 */

use App\Models\Department;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

/** A real 1x1 PNG. */
function onePixelPngBase64(): string
{
    return 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';
}

beforeEach(function () {
    Storage::fake('public');

    $dept = Department::create([
        'dept_name' => 'Quality Assurance',
        'dept_code' => 'QA',
        'visibility_type' => 'global',
    ]);

    $this->user = User::create([
        'name' => 'QA Staff',
        'email' => 'staff@example.com',
        'password' => Hash::make('password'),
        'role' => 'staff',
        'level' => 2,
        'department_id' => $dept->id,
    ]);
});

test('a png uploaded under an html name is not stored as html', function () {
    // The exploit shape: content passes mimes:png, the NAME carries .html.
    $file = UploadedFile::fake()->create('pwn.html', 10, 'image/png');

    $this->actingAs($this->user)
        ->patch(route('profile.signature'), ['signature_file' => $file]);

    $this->user->refresh();

    expect($this->user->signature_path)->not->toBeNull()
        ->and($this->user->signature_path)->toEndWith('.png')
        ->and($this->user->signature_path)->not->toContain('.html');
});

test('an svg name cannot ride in either', function () {
    $file = UploadedFile::fake()->create('pwn.svg', 10, 'image/png');

    $this->actingAs($this->user)
        ->patch(route('profile.signature'), ['signature_file' => $file]);

    $this->user->refresh();

    expect($this->user->signature_path)->toEndWith('.png')
        ->and($this->user->signature_path)->not->toContain('.svg');
});

test('an ordinary png upload still works', function () {
    $file = UploadedFile::fake()->create('signature.png', 10, 'image/png');

    $this->actingAs($this->user)
        ->patch(route('profile.signature'), ['signature_file' => $file]);

    $this->user->refresh();

    expect($this->user->signature_path)->toEndWith('.png');
    Storage::disk('public')->assertExists($this->user->signature_path);
});

test('a drawn signature that is not really a png is refused', function () {
    $notAnImage = 'data:image/png;base64,' . base64_encode('<script>alert(document.cookie)</script>');

    $response = $this->actingAs($this->user)
        ->patch(route('profile.signature'), ['signature_data' => $notAnImage]);

    $response->assertSessionHasErrors();

    $this->user->refresh();
    expect($this->user->signature_path)->toBeNull();
    expect(Storage::disk('public')->allFiles('signatures'))->toBeEmpty();
});

test('a genuinely drawn signature is still accepted', function () {
    $drawn = 'data:image/png;base64,' . onePixelPngBase64();

    $this->actingAs($this->user)
        ->patch(route('profile.signature'), ['signature_data' => $drawn]);

    $this->user->refresh();

    expect($this->user->signature_path)->not->toBeNull()
        ->and($this->user->signature_path)->toEndWith('.png');
    Storage::disk('public')->assertExists($this->user->signature_path);
});

test('a rejected signature does not destroy the one already on file', function () {
    // The old file used to be deleted before the new one was validated, so
    // refusing a bad payload left signature_path pointing at nothing. Found
    // while adding the PNG check above, not in the wild.
    $existing = 'signatures/signature_' . $this->user->id . '_old.png';
    Storage::disk('public')->put($existing, base64_decode(onePixelPngBase64()));
    $this->user->signature_path = $existing;
    $this->user->save();

    $this->actingAs($this->user)
        ->patch(route('profile.signature'), [
            'signature_data' => 'data:image/png;base64,' . base64_encode('<script>alert(1)</script>'),
        ])
        ->assertSessionHasErrors();

    $this->user->refresh();

    expect($this->user->signature_path)->toBe($existing);
    Storage::disk('public')->assertExists($existing);
});
