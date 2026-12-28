<?php

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Support\AdminPlane;
use App\Modules\Admin\Theme\AdminChromeResolver;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Identity\Support\UserPreferences;
use App\Modules\Shared\Support\Cast;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Persists the per-user Customizer override (users.preferences.theme) — the fetch()/JSON
 * endpoint behind the floating launcher. Registered once per plane (admin.* + platform.*)
 * because the two consoles live on different hosts and fetch() must stay same-origin.
 *
 * Only the submitted axes are written (per-field pin), each one key of preferences.theme on its
 * own (UserPreferences): the other keys of the column — a list's columns, a page size, saved by
 * another screen or tab — are never rewritten. `preferences` is guarded on the model, so this
 * validated setter is the theme's single write path. Responses mirror the DAM controllers:
 * validation errors come back as JSON 422 for the fetch client.
 */
final class ThemePreferenceController
{
    public function store(Request $request, AdminChromeResolver $resolver, SupportSession $support): JsonResponse
    {
        $user = $this->user();

        try {
            $validated = $request->validate($this->rules());
        } catch (ValidationException $e) {
            return response()->json(['message' => $e->getMessage(), 'errors' => $e->errors()], 422);
        }

        foreach (Cast::arr($validated) as $field => $value) {
            UserPreferences::set($user, ['theme', (string) $field], $value);
        }
        UserPreferences::reload($user);

        // A support session saves nothing (UserPreferences), so the stored look would undo the click:
        // answer with the look that was asked for, on this copy of the member only. destroy() does the same.
        if ($support->active()) {
            $preferences = Cast::arr($user->preferences);
            $user->preferences = [...$preferences, 'theme' => [...Cast::arr($preferences['theme'] ?? null), ...Cast::arr($validated)]];
        }

        return response()->json(['attributes' => $resolver->attributes($user)]);
    }

    /**
     * Reset drops this PLANE's per-user pins, letting the site/app default show through.
     * The tenant admin clears every axis; the platform console — whose launcher shows
     * the scheme and the text size — clears those two, so an operator's sidebar/topbar/
     * position pins for tenant admins survive a console reset (the sidebar size too: the
     * console's menu button shares that one preference with the tenant admin).
     */
    public function destroy(Request $request, AdminChromeResolver $resolver, SupportSession $support): JsonResponse
    {
        $user = $this->user();

        // `axis` gives back one choice only ("Về mặc định" under the text size); without it, the panel's reset.
        try {
            $axis = Cast::string(Cast::arr($request->validate(['axis' => ['sometimes', 'string', Rule::in(['text_size'])]]))['axis'] ?? null);
        } catch (ValidationException $e) {
            return response()->json(['message' => $e->getMessage(), 'errors' => $e->errors()], 422);
        }

        // The console's panel shows the scheme and the text size: its reset gives back those two.
        $dropped = $axis !== '' ? [$axis] : (AdminPlane::isPlatform() ? ['scheme', 'text_size'] : null);
        foreach ($dropped ?? [null] as $field) {
            UserPreferences::forget($user, $field === null ? ['theme'] : ['theme', $field]);
        }
        UserPreferences::reload($user);

        if ($support->active()) {
            $preferences = Cast::arr($user->preferences);
            $kept = $dropped === null ? [] : Arr::except(Cast::arr($preferences['theme'] ?? null), $dropped);
            $user->preferences = [...$preferences, 'theme' => $kept];
        }

        return response()->json(['attributes' => $resolver->attributes($user)]);
    }

    private function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    private function rules(): array
    {
        $rules = [];
        foreach (AdminChromeResolver::FIELDS as $field => $allowed) {
            // the scheme also takes "follow the device", as My account does
            $rules[$field] = ['sometimes', 'string', Rule::in($field === 'scheme' ? [...$allowed, AdminChromeResolver::SCHEME_AUTO] : $allowed)];
        }

        return $rules;
    }
}
