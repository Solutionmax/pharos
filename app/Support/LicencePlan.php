<?php

namespace App\Support;

use App\Models\StatusPage;
use App\Services\License;
use Illuminate\Support\Carbon;

/**
 * What the installation holds, read once for the screens that explain it.
 * Nothing here decides access: License and the controllers do. This only puts
 * the same answers side by side so a page can say them in plain words.
 */
final class LicencePlan
{
    /**
     * The four plans as sold, cheapest first. Wording only: which features a
     * key carries decides what works, and prices live in the shop.
     *
     * @var array<string, array{name: string, term: string, slug: ?string, includes: list<string>}>
     */
    public const PLANS = [
        'free' => ['name' => 'Free', 'term' => 'Always', 'slug' => null, 'includes' => ['1 status page', 'Name and accent colour', 'Powered by Pharos in the footer']],
        'brand_pack' => ['name' => 'Brand pack', 'term' => 'One time', 'slug' => 'brand-pack', 'includes' => ['Your logo for light and dark', 'Favicon, email header and wording', 'No footer credit']],
        'supported' => ['name' => 'Supported', 'term' => 'Yearly', 'slug' => 'supported', 'includes' => ['Up to 5 status pages', self::WATCH_INCLUDED, 'Private pages with a password', 'Support by email, within a working day', 'Brand pack included, yours to keep']],
        'commercial' => ['name' => 'Commercial', 'term' => 'Yearly · quoted', 'slug' => 'commercial', 'includes' => ['Unlimited status pages', 'Your own changes may stay private', 'Everything in Supported']],
    ];

    /**
     * Three more status pages on top of any plan with a ceiling, bought once and
     * as often as needed. Sold beside the ladder, not as a step on it.
     *
     * @var array{name: string, term: string, slug: string, includes: list<string>}
     */
    public const PAGES_PACK = ['name' => 'Pages pack', 'term' => 'One time', 'slug' => 'pages-pack', 'includes' => ['Three extra status pages, bought once. For when you need more pages and no yearly plan.']];

    public const WATCH_INCLUDED = 'Outside watch included';

    /**
     * The one price in the app: Outside watch is a small service of its own, and its
     * screen says what it costs. ponytail: fixed text, so an install shows a new price
     * only after its next update; ask the shop for it when the price starts to move.
     */
    public const OUTSIDE_WATCH = ['month' => '€4', 'year' => '€39'];

    /**
     * What each plan means for the things a buyer compares. Wording only, for
     * the lines "from this to that" in the order and quote windows. "private"
     * is the Commercial licence's right to keep your own changes to the code
     * private; "private_pages" is the password on a status page (multi_pages).
     *
     * @var array<string, array{pages: string, limit: ?int, support: string, branded: bool, private: bool, private_pages: bool}>
     */
    private const MEANS = [
        'free' => ['pages' => '1', 'limit' => 1, 'support' => 'None', 'branded' => false, 'private' => false, 'private_pages' => false],
        'brand_pack' => ['pages' => '1', 'limit' => 1, 'support' => 'None', 'branded' => true, 'private' => false, 'private_pages' => false],
        'supported' => ['pages' => 'Up to 5', 'limit' => 5, 'support' => 'By email, within a working day', 'branded' => true, 'private' => false, 'private_pages' => true],
        'commercial' => ['pages' => 'Unlimited', 'limit' => null, 'support' => 'By email, within a working day', 'branded' => true, 'private' => true, 'private_pages' => true],
    ];

    /**
     * A plan or the Pages pack, by the key the order routes use.
     *
     * @return array{name: string, term: string, slug: ?string, includes: list<string>}|null
     */
    public static function item(string $key): ?array
    {
        return self::PLANS[$key] ?? ($key === 'pages_pack' ? self::PAGES_PACK : null);
    }

    /** "1 + 3 from the Pages pack": the plan's own pages, then the bought ones. */
    public static function split(int $base, int $extra): string
    {
        return __(':base + :extra from the Pages pack', ['base' => $base, 'extra' => $extra]);
    }

    /** The page count in those words, or null without a pack or without a ceiling. */
    public function pagesSplit(): ?string
    {
        return $this->extraPages > 0 && $this->basePageLimit !== null ? self::split($this->basePageLimit, $this->extraPages) : null;
    }

    /** A plan's pages for the order window, with the packs this installation holds: "5 + 3". */
    private static function pagesOf(string $plan, int $extra): string
    {
        $means = self::MEANS[$plan];

        return $extra > 0 && $means['limit'] !== null ? $means['limit'].' + '.$extra : $means['pages'];
    }

    /**
     * What changes when this installation moves to another plan, or adds a Pages pack, line by line.
     *
     * @return list<array{label: string, from: string, to: string}>
     */
    public function changes(string $to): array
    {
        if ($to === 'pages_pack') {
            $more = $this->extraPages + License::PAGES_PER_PACK;

            return [
                ['label' => 'Status pages', 'from' => self::pagesOf($this->current(), $this->extraPages), 'to' => self::pagesOf($this->current(), $more)],
                // Translated here: the number goes inside the words.
                ['label' => 'Extra pages', 'from' => $this->extraPages > 0 ? (string) $this->extraPages : 'None', 'to' => __(':n, no end date', ['n' => $more])],
            ];
        }

        $now = self::MEANS[$this->current()];
        $then = self::MEANS[$to];

        $rows = [
            ['label' => 'Status pages', 'from' => self::pagesOf($this->current(), $this->extraPages), 'to' => self::pagesOf($to, $this->extraPages)],
            ['label' => 'Support', 'from' => $now['support'], 'to' => $then['support']],
            $now['branded']
                ? ['label' => 'Branding', 'from' => 'Yours', 'to' => 'Stays yours, no end date']
                : ['label' => 'Branding', 'from' => 'Pharos', 'to' => 'Your logo, favicon and email header'],
        ];
        if (! $now['branded']) {
            $rows[] = ['label' => 'Footer credit', 'from' => 'Powered by Pharos', 'to' => 'Removed'];
        }
        if (! $now['private_pages'] && $then['private_pages']) {
            $rows[] = ['label' => 'Private status pages', 'from' => 'No', 'to' => 'With a password'];
        }
        if ($then['private']) {
            $rows[] = ['label' => 'Your own changes', 'from' => 'Open licence', 'to' => 'May stay private'];
        }

        return $rows;
    }

    /** The first plan above the current one: the step the screen points at. */
    public function next(): ?string
    {
        foreach (array_keys(self::PLANS) as $key) {
            if ($this->isUpgrade($key)) {
                return $key;
            }
        }

        return null;
    }

    /** @param list<string> $signedFeatures */
    private function __construct(
        public readonly bool $hasKey,
        public readonly array $signedFeatures,
        public readonly bool $brandPack,
        public readonly bool $multiPage,
        public readonly ?int $pageLimit,
        public readonly ?int $basePageLimit,
        public readonly int $extraPages,
        public readonly ?int $signedPageLimit,
        public readonly int $activePages,
        public readonly bool $expired,
        public readonly ?Carbon $expiresAt,
        public readonly ?int $daysLeft,
        public readonly ?string $issuedTo,
        public readonly ?string $boundTo,
    ) {}

    public static function read(License $license): self
    {
        $payload = $license->payload();
        $features = array_values(array_filter((array) ($payload['features'] ?? []), 'is_string'));
        $signedLimit = $payload['limits']['status_pages'] ?? null;

        return new self(
            hasKey: $payload !== null,
            signedFeatures: $features,
            brandPack: $license->has(License::FEATURE_BRAND_PACK),
            multiPage: $license->has(License::FEATURE_MULTI_PAGES),
            pageLimit: $license->statusPageLimit(),
            basePageLimit: $license->basePageLimit(),
            extraPages: $license->extraPages(),
            signedPageLimit: is_int($signedLimit) ? $signedLimit : null,
            activePages: StatusPage::query()->whereNull('archived_at')->count(),
            expired: $license->expired(),
            expiresAt: $license->expiresAt(),
            daysLeft: $license->daysLeft(),
            issuedTo: $license->issuedTo(),
            boundTo: $payload !== null ? $license->boundTo($payload) : null,
        );
    }

    /** The key names the feature, whether or not its term still runs. */
    public function signed(string $feature): bool
    {
        return in_array($feature, $this->signedFeatures, true);
    }

    /** Multi page was bought but the term is over. */
    public function multiPageEnded(): bool
    {
        return $this->expired && $this->signed(License::FEATURE_MULTI_PAGES);
    }

    /** Another page can be created or an archived one brought back. */
    public function hasRoom(): bool
    {
        return $this->pageLimit === null || $this->activePages < $this->pageLimit;
    }

    /**
     * The plan this installation matches today. A lapsed Supported key keeps its
     * Brand pack, so it reads as Brand pack; a Multi page key with a ceiling
     * reads as Supported, one without as Commercial.
     */
    public function current(): string
    {
        return match (true) {
            $this->multiPage && $this->pageLimit === null => 'commercial',
            $this->multiPage => 'supported',
            $this->brandPack => 'brand_pack',
            default => 'free',
        };
    }

    /** A plan above the current one, worth a button. */
    public function isUpgrade(string $plan): bool
    {
        $order = array_keys(self::PLANS);

        return array_search($plan, $order, true) > array_search($this->current(), $order, true);
    }

    public static function buyUrl(string $plan): ?string
    {
        if ($plan === 'commercial') {
            return (string) config('pharos.quote_url');
        }

        $slug = self::item($plan)['slug'] ?? null;

        return $slug ? rtrim((string) config('pharos.portal_buy_url'), '/').'/'.$slug : null;
    }

    public function name(): string
    {
        return self::PLANS[$this->current()]['name'];
    }
}
