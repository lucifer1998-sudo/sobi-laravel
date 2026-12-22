<?php

namespace App\Http\Controllers\Auth;

use App\Rules\Recaptcha;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\Request;
use Laravel\Fortify\Http\Controllers\PasswordResetLinkController as FortifyPasswordResetLinkController;

/**
 * Fortify's "forgot password" endpoint with a reCAPTCHA check in front, since
 * it sends an email to any address it's given. Swapped in for Fortify's own
 * controller in FortifyServiceProvider.
 */
class PasswordResetLinkController extends FortifyPasswordResetLinkController
{
    public function store(Request $request): Responsable
    {
        $request->validate(['recaptcha_token' => [new Recaptcha('forgot_password')]]);

        return parent::store($request);
    }
}
