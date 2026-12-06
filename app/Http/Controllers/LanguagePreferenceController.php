<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class LanguagePreferenceController extends Controller
{
    public function update(Request $request): Response
    {
        $validated = $request->validate([
            'locale' => ['required', Rule::in(['en', 'fil'])],
        ]);

        $locale = $validated['locale'];

        if ($request->user()) {
            $request->user()->forceFill(['preferred_locale' => $locale])->save();
        }

        $request->session()->put('preferred_locale', $locale);

        $cookie = cookie(
            'mission_lokal_locale',
            $locale,
            60 * 24 * 365,
            '/',
            null,
            $request->isSecure(),
            true,
            false,
            'lax',
        );

        if ($request->expectsJson()) {
            return response()->json(['locale' => $locale])->withCookie($cookie);
        }

        return back(303)->withCookie($cookie);
    }
}
