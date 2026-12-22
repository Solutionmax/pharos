<?php

namespace Tests\Support;

use App\Models\Setting;
use App\Models\TextGroup;
use App\Models\TextRecipient;
use App\Services\License;
use App\Services\SafeHttp;
use App\Services\TextChannel;
use App\Support\PhoneNumber;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/** A Supported key, a Twilio that never leaves the machine, and people to text. */
trait FakesTwilio
{
    protected const SID = 'AC'.'0123456789abcdef0123456789abcdef';

    /** Not a real one: 32 characters, as Twilio's are. */
    protected const AUTH = 'fake-auth-value-for-tests-only-1';

    protected const SENDER = '+3197010280001';

    /** @param  list<string>  $features */
    protected function licence(array $features = [License::FEATURE_MULTI_PAGES], ?string $expires = null): void
    {
        $pair = sodium_crypto_sign_keypair();
        config(['pharos.license_public_key' => sodium_bin2hex(sodium_crypto_sign_publickey($pair))]);
        $json = (string) json_encode(array_filter([
            'product' => 'pharos', 'issued_to' => 'customer@example.com', 'features' => $features,
            'issued_at' => '2026-08-25', 'expires_at' => $expires,
        ]), JSON_UNESCAPED_SLASHES);
        $b64 = fn (string $raw) => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
        Setting::put('license.key', $b64($json).'.'.$b64(sodium_crypto_sign_detached($json, sodium_crypto_sign_secretkey($pair))));
        Cache::forget('license.payload');
    }

    /** Twilio, answering $message to a text and $numbers to the check. */
    protected function twilio(mixed $message = null, mixed $numbers = null): void
    {
        // Resolves without DNS, to an address SafeHttp takes for a public one.
        $this->app->instance(SafeHttp::class, new class extends SafeHttp
        {
            public function addresses(string $host): array
            {
                return ['203.0.113.10'];
            }
        });
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([
            '*/IncomingPhoneNumbers.json*' => $numbers ?? Http::response(['incoming_phone_numbers' => [
                ['phone_number' => self::SENDER, 'capabilities' => ['voice' => false, 'sms' => true, 'mms' => false, 'fax' => false]],
            ]]),
            '*/Messages.json' => $message ?? Http::response(['sid' => 'SM1', 'status' => 'queued'], 201),
        ]);
    }

    protected function textsOn(string $mode = 'some', int $limit = 500, string $countries = '+31, +32, +49'): void
    {
        TextChannel::save([
            'mode' => $mode, 'sid' => self::SID, 'token' => self::AUTH, 'from' => self::SENDER,
            'limit' => $limit, 'countries' => $countries,
        ]);
    }

    /** @param  array<string, mixed>  $with */
    protected function person(string $phone, ?string $name = 'Sam', ?TextGroup $group = null, array $with = []): TextRecipient
    {
        return TextRecipient::create($with + [
            'name' => $name,
            'text_group_id' => $name === null ? null : ($group ?? TextGroup::firstOrCreate(['name' => 'On call team']))->id,
        ] + PhoneNumber::columns($phone));
    }

    /** @return list<array{To: string, From: string, Body: string}> */
    protected function texts(): array
    {
        return Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/Messages.json'))
            ->map(fn (array $pair) => $pair[0]->data())->values()->all();
    }
}
