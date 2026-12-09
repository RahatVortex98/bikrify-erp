<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;

class PasswordResetLinkController extends Controller
{
    public function create()
    {
        return view('auth.forgot-password');
    }

    public function store(Request $request)
    {
        $request->validate(['email' => ['required', 'email']]);

        // Always return the same response, whether or not the address
        // belongs to an account, so the endpoint cannot be used to
        // enumerate registered emails.
        Password::sendResetLink($request->only('email'));

        return back()->with('status', 'If an account exists for that email address, a password reset link has been sent.');
    }
}
