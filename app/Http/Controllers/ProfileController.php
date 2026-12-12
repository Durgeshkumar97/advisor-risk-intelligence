<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProfileUpdateRequest;
use App\Models\ClientIntake;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Support\Str;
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
        $user = $request->user();
        $previousEmail = $user->email;

        $user->fill($request->validated());

        DB::transaction(function () use ($user, $previousEmail): void {
            if ($user->isDirty('email')) {
                $user->email_verified_at = null;

                // The free-trial signup is tied to the user by email alone, and
                // users:purge finds it, and the document uploaded with it, that
                // way. It keeps the email as typed, hence LOWER().
                ClientIntake::query()
                    ->whereRaw('LOWER(email) = ?', [Str::lower($previousEmail)])
                    ->update(['email' => $user->email]);
            }

            $user->save();
        });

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

        // Soft delete. The 30-day promise in the flash message below is kept by
        // the users:purge command (PurgeDeletedUsers, RETENTION_DAYS = 30),
        // scheduled daily at 02:00 in bootstrap/app.php.
        $user->delete();

        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return Redirect::to('/')->with('success', 'Your account has been deactivated and is scheduled for permanent deletion in 30 days. Email support@risksignal.in within 30 days to recover it.');
    }
}
