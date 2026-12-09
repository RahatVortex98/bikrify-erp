<?php

namespace App\Http\Controllers;

use App\Services\InvitationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rules\Password;

final class InvitationAcceptController extends Controller
{
    public function show(string $token, InvitationService $invitations)
    {
        $invitation = $invitations->findByPlainToken($token);
        if (! $invitation || ! $invitation->isUsable()) {
            return view('auth.invite-invalid');
        }
        return view('auth.invite-accept', ['invitation' => $invitation]);
    }

    public function store(Request $request, string $token, InvitationService $invitations)
    {
        $invitation = $invitations->findByPlainToken($token);
        if (! $invitation || ! $invitation->isUsable()) {
            return back()->withErrors(['email' => 'This invitation is invalid or has expired.']);
        }
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'confirmed', Password::min(8)],
        ]);
        try {
            $user = $invitations->accept($invitation, $data);
        } catch (\InvalidArgumentException $e) {
            return back()->withErrors(['email' => $e->getMessage()]);
        }
        Auth::login($user);
        return redirect()->route('app.dashboard')->with('status', "Welcome to {$invitation->tenant->name}.");
    }
}
