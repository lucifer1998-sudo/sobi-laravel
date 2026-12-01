<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Support\EditableEmails;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The backoffice Settings screens: app-wide booking rules, and the wording of
 * the emails guests receive. Owners and staff only (enforced on the routes).
 */
class SettingsController extends Controller
{
    public function rules(): JsonResponse
    {
        return response()->json($this->currentRules());
    }

    public function updateRules(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'verification_hours' => 'required|integer|min:1|max:168',
            'non_refundable_percent' => 'required|integer|min:0|max:100',
            'approval_hours' => 'sometimes|required|integer|min:1|max:720',
        ]);

        Setting::put('verification_hours', (int) $validated['verification_hours']);
        Setting::put('non_refundable_percent', (int) $validated['non_refundable_percent']);
        if (isset($validated['approval_hours'])) {
            Setting::put('approval_hours', (int) $validated['approval_hours']);
        }

        return response()->json($this->currentRules());
    }

    /**
     * The business's Zelle details, shown to guests who choose to pay a long
     * stay by Zelle. One set for every listing.
     */
    public function payments(): JsonResponse
    {
        return response()->json(Setting::get('zelle') ?? ['recipient' => '', 'handle' => '', 'note' => '']);
    }

    public function updatePayments(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'recipient' => 'nullable|string|max:120',
            'handle' => 'nullable|string|max:120',
            'note' => 'nullable|string|max:500',
        ]);

        Setting::put('zelle', [
            'recipient' => trim((string) ($validated['recipient'] ?? '')),
            'handle' => trim((string) ($validated['handle'] ?? '')),
            'note' => trim((string) ($validated['note'] ?? '')),
        ]);

        return $this->payments();
    }

    /**
     * Every editable email, with which languages have their own wording.
     */
    public function emails(): JsonResponse
    {
        $emails = [];

        foreach (EditableEmails::all() as $key => $email) {
            $saved = Setting::get($email['setting']) ?? [];
            $customised = [];
            foreach (EditableEmails::LOCALES as $locale) {
                if (($saved[$locale]['subject'] ?? '') !== '' || ($saved[$locale]['body'] ?? '') !== '') {
                    $customised[] = $locale;
                }
            }

            $emails[] = [
                'key' => $key,
                'name' => $email['name'],
                'description' => $email['description'],
                'recipient' => $email['recipient'],
                'sent_when' => $email['sent_when'],
                'customised_locales' => $customised,
            ];
        }

        return response()->json($emails);
    }

    public function email(string $key): JsonResponse
    {
        return response()->json($this->currentEmail($key, $this->findEmail($key)));
    }

    public function updateEmail(Request $request, string $key): JsonResponse
    {
        $email = $this->findEmail($key);

        $validated = $request->validate([
            'wording' => 'required|array',
            'wording.*.subject' => 'nullable|string|max:200',
            'wording.*.body' => 'nullable|string|max:5000',
        ]);

        $wording = [];
        foreach (EditableEmails::LOCALES as $locale) {
            $wording[$locale] = [
                // Blank means "use the default wording".
                'subject' => trim((string) ($validated['wording'][$locale]['subject'] ?? '')),
                'body' => trim((string) ($validated['wording'][$locale]['body'] ?? '')),
            ];
        }

        Setting::put($email['setting'], $wording);

        return response()->json($this->currentEmail($key, $email));
    }

    private function findEmail(string $key): array
    {
        $email = EditableEmails::find($key);

        if (! $email) {
            abort(404);
        }

        return $email;
    }

    private function currentRules(): array
    {
        return [
            'verification_hours' => (int) Setting::get('verification_hours'),
            'non_refundable_percent' => (int) Setting::get('non_refundable_percent'),
            'approval_hours' => (int) Setting::get('approval_hours'),
        ];
    }

    private function currentEmail(string $key, array $email): array
    {
        $saved = Setting::get($email['setting']) ?? [];
        $wording = [];

        foreach (EditableEmails::LOCALES as $locale) {
            $wording[$locale] = [
                'subject' => $saved[$locale]['subject'] ?? '',
                'body' => $saved[$locale]['body'] ?? '',
                'default_subject' => trans($email['lang'].'.subject', [], $locale),
                'default_body' => trans($email['lang'].'.body', [], $locale),
            ];
        }

        return [
            'key' => $key,
            'name' => $email['name'],
            'description' => $email['description'],
            'recipient' => $email['recipient'],
            'sent_when' => $email['sent_when'],
            'placeholders' => $email['placeholders'],
            'wording' => $wording,
            // Shown in the preview, so the wording can be read with real-looking values.
            'sample' => array_intersect_key(
                EditableEmails::SAMPLE + ['{hours}' => (string) Setting::get('verification_hours')],
                $email['placeholders'],
            ),
        ];
    }
}
