<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Admin\TwoFactorController;
use App\Models\User;
use App\Services\Localization;
use Closure;
use Illuminate\Http\Request;

class UseLocale
{
    public function handle(Request $request, Closure $next)
    {
        // Between the password and the code nobody is signed in yet, but it is known who is at the door.
        $user = $request->user() ?? ($request->is('admin/two-factor')
            ? User::find($request->session()->get(TwoFactorController::PENDING)) : null);
        $locale = $request->is('admin', 'admin/*') ? ($user->locale ?? 'en') : 'en';

        return Localization::run($locale, fn () => $next($request));
    }
}
