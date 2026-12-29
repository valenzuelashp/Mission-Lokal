<?php

namespace App\Services\Documents;

use App\Models\Barangay;
use App\Models\DocumentRequest;
use App\Models\DocumentTemplate;
use App\Models\User;
use Illuminate\Support\Carbon;

class DocumentRenderer
{
    /**
     * @param  array<string, mixed>  $answers
     */
    public function render(DocumentTemplate $template, User $resident, array $answers, ?Carbon $issuedOn = null): string
    {
        $resident->loadMissing(['residentProfile', 'barangay']);
        $profile = $resident->residentProfile;
        $answer = static function (string $key, ?string $fallback = null) use ($answers): ?string {
            $value = trim((string) ($answers[$key] ?? ''));
            if ($value !== '') {
                return $value;
            }

            $fallback = trim((string) $fallback);

            return $fallback !== '' ? $fallback : null;
        };

        $submittedName = $answer('name');
        $firstName = $submittedName ?? $answer('first_name', $resident->first_name);
        $rawMiddle = $answer('middle_name', $resident->middle_name);
        $middleName = $rawMiddle !== null && strcasecmp($rawMiddle, 'N/A') !== 0 ? $rawMiddle : null;
        $lastName = $answer('last_name', $answer('surname', $resident->last_name));
        $address = $answer('address', $profile?->address ?: $profile?->house_street) ?? 'the address on record';
        $name = trim(implode(' ', array_filter($submittedName !== null
            ? [$submittedName]
            : [$firstName, $middleName, $lastName, $resident->name_extension])));

        $replacements = [
            'resident_name' => $name !== '' ? mb_strtoupper($name) : 'THE REQUESTING RESIDENT',
            'address' => $address,
            'barangay_name' => $resident->barangay?->name ?: 'this barangay',
            'date' => ($issuedOn ?? now())->timezone(config('app.timezone'))->format('F j, Y'),
            'signatory_name' => trim((string) $template->signatory_name) !== '' ? $template->signatory_name : '________________',
            'signatory_title' => trim((string) $template->signatory_title) !== '' ? $template->signatory_title : 'Barangay Chairman',
        ];

        $profileValues = [
            'first_name' => $resident->first_name,
            'middle_name' => $middleName,
            'last_name' => $resident->last_name,
            'surname' => $resident->last_name,
            'name' => $resident->first_name,
            'address' => $address,
            'birthday' => $profile?->birthday?->format('Y-m-d'),
            'age' => $profile?->birthday?->age === null ? null : (string) $profile->birthday->age,
        ];

        foreach (array_keys(DocumentCatalog::fields()) as $field) {
            $value = $answer($field, $profileValues[$field] ?? null) ?? '';
            if ($value !== '' && $field === 'business_name') {
                $value = mb_strtoupper($value);
            }
            $replacements[$field] = $value !== '' ? $value : '________';
        }

        $body = $template->body;
        foreach ($replacements as $key => $value) {
            $body = str_replace('{{'.$key.'}}', $value, $body);
        }

        return $body;
    }

    public function renderRequest(DocumentRequest $request): string
    {
        $request->loadMissing(['template', 'resident.residentProfile', 'resident.barangay']);

        return $this->render(
            $request->template,
            $request->resident,
            $request->answers ?? [],
            $request->reviewed_at ?? $request->created_at,
        );
    }

    /**
     * @return array{barangay_name: ?string, city: ?string, contact_phone: ?string, logo_url: ?string}
     */
    public function letterhead(?Barangay $barangay): array
    {
        $code = strtolower((string) ($barangay?->code ?? ''));
        $logoFile = $code !== '' ? public_path('images/barangay-'.$code.'-logo.png') : '';
        $phone = trim((string) ($barangay?->contact_phone ?? ''));

        return [
            'barangay_name' => $barangay?->name,
            'city' => $barangay?->city,
            'contact_phone' => ($phone !== '' && strcasecmp($phone, 'N/A') !== 0) ? $phone : null,
            'logo_url' => ($logoFile !== '' && is_file($logoFile)) ? asset('images/barangay-'.$code.'-logo.png') : null,
        ];
    }

    /**
     * @return array{issued_day: string, issued_month: string, issued_year: string}
     */
    public function issuedParts(?Carbon $issuedOn): array
    {
        $issuedOn = ($issuedOn ?? now())->timezone(config('app.timezone'));
        $day = (int) $issuedOn->format('j');

        return [
            'issued_day' => $day.$this->ordinal($day),
            'issued_month' => $issuedOn->format('F'),
            'issued_year' => $issuedOn->format('Y'),
        ];
    }

    private function ordinal(int $day): string
    {
        if (in_array($day % 100, [11, 12, 13], true)) {
            return 'th';
        }

        return match ($day % 10) {
            1 => 'st',
            2 => 'nd',
            3 => 'rd',
            default => 'th',
        };
    }
}
