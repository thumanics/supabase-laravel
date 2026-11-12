<?php

namespace App\Http\Controllers;

use App\Helpers\ResponseServer;
use App\Http\Requests\AppSettingsRequest;
use App\Models\AppSettingsMedia;
use App\Settings\AppSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AppSettingsController extends Controller
{
    public function index(AppSettings $settings)
    {
        return ResponseServer::getSettingsResponse($settings);
    }

    public function store(AppSettingsRequest $request, AppSettings $settings)
    {
        $validated = $request->validated();

        $settings->site_name = $validated['site_name'];
        $settings->site_active = $validated['site_active'];
        $settings->site_web = $validated['site_web'];

        // Only overwrite the optional texts the form actually sent: saving a
        // form without them used to blank site_information and accept_terms
        // (accept_terms is not even accepted by AppSettingsRequest, so every
        // save erased it), and an absent site_description/site_subtitle was
        // a 500 (undefined array key).
        foreach (['site_description', 'site_information', 'site_subtitle', 'accept_terms', 'site_theme'] as $optional) {
            if (array_key_exists($optional, $validated)) {
                $settings->{$optional} = $validated[$optional];
            }
        }

        if ($request->hasFile('site_logo') && $request->file('site_logo')->isValid()) {
            // Utiliser Spatie Media Library pour stocker le logo
            $media = AppSettingsMedia::setMediaForSetting('site_logo', $request->file('site_logo'));
            $settings->site_logo = $media->getUrl();
        }

        $settings->save();

        return ResponseServer::settingsUpdatedSuccess($settings);
    }

    /**
     * The colour theme alone, chosen from the toolbar: the other settings
     * are left as they are.
     */
    public function theme(Request $request, AppSettings $settings): JsonResponse
    {
        $validated = $request->validate([
            'site_theme' => ['required', 'string', Rule::in(AppSettings::THEMES)],
        ]);

        $settings->site_theme = $validated['site_theme'];
        $settings->save();

        return response()->json(['site_theme' => $settings->site_theme]);
    }
}
