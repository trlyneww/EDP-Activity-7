<?php

namespace App\Http\Controllers;

use App\Http\Requests\Profile\UpdatePasswordRequest;
use App\Http\Requests\Profile\UpdateProfileRequest;
use App\Services\LegacyPasswordVerifier;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    public function edit(): Response
    {
        return Inertia::render('Profile/Edit');
    }

    public function update(UpdateProfileRequest $request): RedirectResponse
    {
        $user = $request->user();
        $validated = $request->validated();

        $fullName = trim(($validated['first_name'] ?? '').' '.($validated['last_name'] ?? ''));

        $user->update([
            'first_name' => $validated['first_name'] ?? null,
            'last_name' => $validated['last_name'] ?? null,
            'name' => $fullName !== '' ? $fullName : $user->username,
            'email' => $validated['email'],
            'phone_number' => $validated['phone_number'] ?? null,
            'address' => $validated['address'] ?? null,
        ]);

        return back()->with('success', 'Profile details updated.');
    }

    public function updatePassword(UpdatePasswordRequest $request, LegacyPasswordVerifier $verifier): RedirectResponse
    {
        $user = $request->user();
        $validated = $request->validated();

        if (! $verifier->verify($validated['current_password'], (string) $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => 'The current password is incorrect.',
            ]);
        }

        $user->password = $validated['password'];
        $user->save();

        return back()->with('success', 'Password updated successfully.');
    }
}
