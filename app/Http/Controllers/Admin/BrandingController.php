<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Middleware\SecurityHeaders;
use App\Models\Setting;
use App\Services\Branding;
use App\Services\ImageCleaner;
use App\Services\ImageNotCleaned;
use App\Services\License;
use App\Services\PageContext;
use App\Services\PageUrls;
use App\Services\PortalOrders;
use App\Support\LicencePlan;
use App\Support\UploadLimit;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class BrandingController extends Controller
{
    /**
     * The upload rules in one table, so the screen can print the same limits the
     * validator enforces. SVG is deliberately not accepted: it can carry script,
     * and these files are served to every visitor of the status page.
     */
    public const UPLOADS = [
        'logo' => ['mimes' => ['png', 'jpg', 'jpeg', 'webp'], 'max_kb' => 512, 'max_width' => 1200, 'max_height' => 400],
        'logo_dark' => ['mimes' => ['png', 'jpg', 'jpeg', 'webp'], 'max_kb' => 512, 'max_width' => 1200, 'max_height' => 400],
        'favicon' => ['mimes' => ['png', 'ico', 'webp'], 'max_kb' => 128, 'max_width' => 512, 'max_height' => 512],
    ];

    /** Setting key per upload field. */
    protected const PATHS = ['logo' => 'brand.logo_path', 'logo_dark' => 'brand.logo_dark_path', 'favicon' => 'brand.favicon_path'];

    public function __construct(protected License $license, protected Branding $branding, protected ImageCleaner $images) {}

    /** @return list<string> */
    public static function uploadRules(string $field): array
    {
        $spec = self::UPLOADS[$field];

        return [
            'sometimes',
            // One reason is enough: an SVG is no image, so its type and size say nothing more.
            'bail',
            // Laravel's "image" rule knows no ICO, so it would refuse every .ico
            // favicon the form invites. The mimes rule reads the file's content.
            ...($field === 'favicon' ? [] : ['image']),
            'mimes:'.implode(',', $spec['mimes']),
            'max:'.$spec['max_kb'],
            'dimensions:max_width='.$spec['max_width'].',max_height='.$spec['max_height'],
        ];
    }

    public function edit(PortalOrders $orders)
    {
        // An order placed from this screen: fetch its key as soon as the shop has it.
        $collected = auth()->user()->isAdmin() ? $orders->collect() : null;
        if ($collected === true) {
            $to = $this->license->issuedTo();
            $plan = LicencePlan::read($this->license);

            return redirect()->to(PageUrls::route('admin.branding'))
                ->with('status', ($to
                    ? __('Payment received. Key activated for :to. Plan: :plan.', ['to' => $to, 'plan' => $plan->name()])
                    : __('Payment received. Key activated. Plan: :plan.', ['plan' => $plan->name()])).$this->pagesLine($plan));
        }
        if (is_string($collected)) {
            return redirect()->to(PageUrls::route('admin.branding'))->withErrors(['order' => $collected]);
        }

        $plan = LicencePlan::read($this->license);
        $canOrder = auth()->user()->isAdmin() && PortalOrders::available();

        $view = view('admin.branding', [
            'plan' => $plan,
            'canOrder' => $canOrder,
            // A quote for a commercial licence travels the way feedback does.
            'canQuote' => auth()->user()->isAdmin() && (string) config('pharos.feedback_url') !== '',
            'orderWaiting' => $collected === false && $orders->waiting(),
            'uploads' => self::UPLOADS,
            // Kept on disk while no key is active, so a returning key restores them.
            'saved' => collect(self::PATHS)->map(fn (string $key) => (bool) Setting::get($key))->all(),
            'defaults' => [
                'logo' => $this->branding->builtInAssetUrl('pharos-logo.svg'),
                'logo_white' => $this->branding->builtInAssetUrl('pharos-logo-white.svg'),
                'mark' => $this->branding->builtInAssetUrl('pharos-mark.svg'),
                'mark_white' => $this->branding->builtInAssetUrl('pharos-mark-white.svg'),
                'favicon' => $this->branding->builtInAssetUrl('pharos-favicon.svg'),
                'email_logo' => $this->branding->builtInAssetUrl('pharos-email-logo.png'),
            ],
            'brand' => [
                'name' => $this->branding->name(),
                'accent' => $this->branding->accent(),
                'credit_hidden' => $this->branding->creditHidden(),
                'logo' => $this->branding->logoUrl(),
                'logo_dark' => $this->branding->logoDarkUrl(),
                'favicon' => $this->branding->faviconUrl(),
                'favicon_custom' => $this->branding->licensed() && $this->branding->faviconUrl() !== $this->branding->builtInAssetUrl('pharos-favicon.svg'),
            ],
            'licensed' => $this->license->has(License::FEATURE_BRAND_PACK),
            'issuedTo' => $this->license->issuedTo(),
            'expiresAt' => $this->license->expiresAt(),
            'daysLeft' => $this->license->daysLeft(),
            'expiringSoon' => $this->license->expiringSoon(),
            'boundTo' => $this->license->payload() ? $this->license->boundTo($this->license->payload()) : null,
        ]);

        // An order button leads to the website when the shop cannot answer, and the order
        // window ends at Stripe's payment page, each by a redirect that follows a form.
        // Only the page that shows the window may lead to Stripe.
        $formAction = trim(($canOrder ? PortalOrders::websiteOrigin() : '')
            .(request()->session()->has('order') ? ' '.PortalOrders::CHECKOUT_ORIGIN : ''));

        return $formAction !== ''
            ? response($view)->header('Content-Security-Policy', SecurityHeaders::policy(formAction: $formAction))
            : $view;
    }

    public function update(Request $request)
    {
        UploadLimit::refuseOversized($request, array_map(fn (array $spec) => $spec['max_kb'] * 1024, self::UPLOADS));
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'accent' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'credit_hidden' => ['sometimes', 'boolean'],
            'logo' => self::uploadRules('logo'),
            'favicon' => self::uploadRules('favicon'),
            'logo_dark' => self::uploadRules('logo_dark'),
            'remove_logo' => ['sometimes', 'boolean'],
            'remove_logo_dark' => ['sometimes', 'boolean'],
            'remove_favicon' => ['sometimes', 'boolean'],
        ]);

        // Everything after the name and colour is the paid half. Gated server side;
        // hiding the inputs alone would only be decoration.
        $licensed = $this->license->has(License::FEATURE_BRAND_PACK);
        // Before anything is saved: a picture that cannot be cleaned refuses the form.
        $pictures = $licensed ? $this->storeUploads($request) : [];

        Setting::put('brand.name', $data['name']);
        Setting::put('brand.accent', strtolower($data['accent']));

        if (! $licensed) {
            return redirect()->to(PageUrls::route('admin.branding'))->with('status', 'Branding saved.');
        }

        Setting::put('brand.credit_hidden', ($data['credit_hidden'] ?? false) ? '1' : '0');

        // A new picture replaces the old file, which must not stay behind on disk.
        // A dark logo on its own would leave the light theme with the built-in mark
        // next to a custom dark one; harmless, so not forbidden.
        foreach (self::PATHS as $field => $key) {
            if ($request->boolean('remove_'.$field) || isset($pictures[$field])) {
                $this->deleteStored($key);
            }
            if (isset($pictures[$field])) {
                Setting::put($key, $pictures[$field]);
            }
        }

        return redirect()->to(PageUrls::route('admin.branding'))->with('status', 'Branding saved.');
    }

    /**
     * Every uploaded picture drawn again (see ImageCleaner) and stored under a
     * random name, so no EXIF, GPS or appended bytes reach a visitor. All are
     * cleaned before any is stored: one that fails refuses the whole form.
     *
     * @return array<string, string> field => stored path
     */
    protected function storeUploads(Request $request): array
    {
        $cleaned = [];
        foreach (array_keys(self::PATHS) as $field) {
            $file = $request->file($field);
            if (! $file instanceof UploadedFile) {
                continue;
            }
            try {
                $cleaned[$field] = [$file, $this->images->clean((string) $file->get(), self::UPLOADS[$field]['max_kb'] * 1024)];
            } catch (ImageNotCleaned $e) {
                throw ValidationException::withMessages([$field => $e->getMessage()]);
            }
        }

        $stored = [];
        foreach ($cleaned as $field => [$file, $bytes]) {
            // The name and extension as store() gave them: random, from the content.
            $path = $file->hashName('brand/pages/'.app(PageContext::class)->id());
            if (! Storage::disk('public')->put($path, $bytes)) {
                Storage::disk('public')->delete(array_values($stored));
                throw ValidationException::withMessages([$field => __('The picture could not be saved. Check that the storage folder is writable.')]);
            }
            $stored[$field] = $path;
        }

        return $stored;
    }

    public function activate(Request $request)
    {
        $data = $request->validate(['key' => ['required', 'string']]);

        if (! $this->license->store($data['key'])) {
            return back()->withErrors(['key' => $this->license->whyNot($data['key']) ?? 'That key is not valid for this product.']);
        }

        // Not "Brand pack activated": a Multi page key carries no Brand pack.
        $to = $this->license->issuedTo();
        $plan = LicencePlan::read($this->license);

        return redirect()->to(PageUrls::route('admin.branding'))
            ->with('status', ($to
                ? __('Key activated for :to. Plan: :plan.', ['to' => $to, 'plan' => $plan->name()])
                : __('Key activated. Plan: :plan.', ['plan' => $plan->name()])).$this->pagesLine($plan));
    }

    /** " Status pages: 1 + 3 from the Pages pack." after the plan, for a key that carries packs. */
    protected function pagesLine(LicencePlan $plan): string
    {
        $split = $plan->pagesSplit();

        return $split === null ? '' : ' '.__('Status pages: :pages.', ['pages' => $split]);
    }

    /** Takes the key out; uploads stay on disk so pasting it back restores everything. */
    public function deactivate()
    {
        $this->license->forget();

        return redirect()->to(PageUrls::route('admin.branding'))->with('status', 'Key removed. Branding is back to the free defaults; paste the key again to restore it.');
    }

    /** Replacing an upload must not leave the old file behind on disk. */
    protected function deleteStored(string $key): void
    {
        if ($path = Setting::get($key)) {
            Storage::disk('public')->delete($path);
            Setting::put($key, null);
        }
    }
}
