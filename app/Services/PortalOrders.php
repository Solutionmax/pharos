<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Ordering a plan from the admin. Pharos asks the shop for the price, sends the
 * buyer to the payment page the shop opens, and fetches the new key when they
 * come back. Every call goes out from here; the shop never has to reach this
 * installation, and nothing is sent before an administrator presses a button.
 */
class PortalOrders
{
    /** Plan as the app names it => plan as the shop sells it. A commercial licence is quoted by hand. */
    public const PLANS = ['brand_pack' => 'brand-pack', 'supported' => 'supported', 'pages_pack' => 'pages-pack'];

    /** Where Stripe hosts its payment page; the order window's policy allows exactly this. */
    public const CHECKOUT_ORIGIN = 'https://checkout.stripe.com';

    /** The shop hands a key out for a day; after that the email is the way. */
    private const KEEP_HOURS = 24;

    private const WAIT_MINUTES = 30;

    /** "secret" in the name keeps the value out of the audit log (Setting::auditFilter). */
    private const PENDING = 'license.order_secret';

    public function __construct(private License $license) {}

    /** Ordering needs a public address: the key is tied to it and the buyer returns to it. */
    public static function available(): bool
    {
        return str_contains((string) License::thisHost(), '.') && (string) config('pharos.portal_order_url') !== '';
    }

    /** Something this installation can order here. A Pages pack adds nothing to an unlimited plan. */
    public function orderable(string $plan): bool
    {
        return isset(self::PLANS[$plan]) && self::available()
            && ($plan !== 'pages_pack' || $this->license->statusPageLimit() !== null);
    }

    /**
     * scheme://host[:port] of the buy pages on the website, where an order goes when the
     * shop cannot answer. A page with order buttons must let its forms lead there:
     * browsers apply form-action to the redirect after a form as well.
     */
    public static function websiteOrigin(): string
    {
        $url = parse_url((string) config('pharos.portal_buy_url'));
        $host = (string) ($url['host'] ?? '');
        if (! in_array($url['scheme'] ?? '', ['http', 'https'], true) || ! preg_match('/^[a-z0-9.-]+$/i', $host)) {
            return '';
        }

        return $url['scheme'].'://'.$host.(isset($url['port']) ? ':'.$url['port'] : '');
    }

    /** The host of the shop, for the line that says where the key went. */
    public static function shopHost(): string
    {
        return (string) parse_url((string) config('pharos.portal_order_url'), PHP_URL_HOST);
    }

    /**
     * The price for this installation, with what it already owns taken off.
     *
     * @return array<string, mixed>|null null when the shop cannot be reached or refuses
     */
    public function quote(string $plan): ?array
    {
        $quote = $this->post('quote', $this->order($plan))?->json();

        return is_array($quote) && is_int($quote['price'] ?? null) && is_int($quote['total'] ?? null)
            && is_string($quote['currency'] ?? null) && is_array($quote['deductions'] ?? null) ? $quote : null;
    }

    /** Opens the payment page and remembers the secret the key is fetched with. Null when that failed. */
    public function start(string $plan): ?string
    {
        $secret = bin2hex(random_bytes(32));
        $url = $this->post('start', $this->order($plan) + [
            // Only the hash leaves; the address the buyer returns through carries nothing usable.
            'claim_hash' => hash('sha256', $secret),
            'return_url' => rtrim((string) config('app.url'), '/').'/admin/order/return',
        ])?->json('url');

        if (! is_string($url) || ! self::isStripe($url)) {
            return null;
        }
        Setting::put(self::PENDING, json_encode(['claim' => $secret, 'plan' => $plan, 'at' => now()->timestamp]));

        return $url;
    }

    /**
     * Fetches and activates the key of an order that is still open.
     *
     * @return bool|string|null null: nothing open. false: no key yet. true: activated. A string: why the key was refused.
     */
    public function collect(): bool|string|null
    {
        $pending = $this->pending();
        if ($pending === null) {
            return null;
        }

        $key = $this->post('claim', ['claim' => $pending['claim']], timeout: 4)?->json('key');
        if (! is_string($key)) {
            return false;
        }
        $this->forget();

        return $this->license->store($key) ?: ($this->license->whyNot($key) ?? 'That key is not valid for this product.');
    }

    /** The buyer came back from a payment: for a while the screen says the key is on its way. */
    public function markPaid(): void
    {
        if ($pending = $this->pending()) {
            Setting::put(self::PENDING, json_encode(['paid' => now()->timestamp] + $pending));
        }
    }

    /**
     * A key normally arrives within seconds. After half an hour the screen stops
     * saying so and ordering is open again; the key is still fetched quietly for
     * the rest of the day, and the email has it too.
     */
    public function waiting(): bool
    {
        return (int) ($this->pending()['paid'] ?? 0) > now()->subMinutes(self::WAIT_MINUTES)->timestamp;
    }

    public function forget(): void
    {
        Setting::put(self::PENDING, null);
    }

    /** @return array{claim: string, plan: string, at: int, paid?: int}|null */
    private function pending(): ?array
    {
        $pending = json_decode((string) Setting::get(self::PENDING), true);
        if (! is_array($pending) || ! is_string($pending['claim'] ?? null)) {
            return null;
        }
        if ((int) ($pending['at'] ?? 0) < now()->subHours(self::KEEP_HOURS)->timestamp) {
            $this->forget();

            return null;
        }

        return $pending;
    }

    /** @return array<string, string> */
    private function order(string $plan): array
    {
        return array_filter([
            'plan' => self::PLANS[$plan],
            'domain' => (string) License::thisHost(),
            'key' => $this->license->key(),
        ]);
    }

    /** @param array<string, mixed> $body */
    private function post(string $path, array $body, int $timeout = 10): ?Response
    {
        try {
            $response = Http::timeout($timeout)->acceptJson()->asJson()
                ->withUserAgent('Pharos/'.config('pharos.version'))
                ->post(rtrim((string) config('pharos.portal_order_url'), '/').'/'.$path, $body);
        } catch (ConnectionException) {
            return null;
        }

        return $response->successful() ? $response : null;
    }

    /** The buyer is only ever sent on to Stripe's payment page, whatever the answer says. */
    private static function isStripe(string $url): bool
    {
        return str_starts_with($url, self::CHECKOUT_ORIGIN.'/');
    }
}
