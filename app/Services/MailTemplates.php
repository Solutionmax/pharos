<?php

namespace App\Services;

use App\Enums\IncidentStatus;
use App\Models\IncidentUpdate;
use App\Models\Maintenance;
use App\Models\Setting;
use App\Models\Subscriber;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

/**
 * The mails subscribers receive, as Markdown templates the customer may edit.
 * Only the body and the subject are theirs; the frame around it (logo, accent,
 * the status-page link and the unsubscribe link in the footer) stays ours, so a
 * template can never lose the way out.
 */
class MailTemplates
{
    /** Same rules as IncidentUpdate::messageHtml(): tags are shown, never run. */
    /** The status page's incident colours (partials/tokens), so a mail reads like the page it points to. */
    /** m is maintenance, blue as on the page; n is no state at all (a postmortem), grey. */
    public const TONES = ['ok' => '#12b76a', 'w' => '#f79009', 'p' => '#e86b1c', 'b' => '#f04438', 'm' => '#2e90fa', 'n' => '#98a2b3'];

    public const MARKDOWN = [
        'html_input' => 'escape',
        'allow_unsafe_links' => false,
        'renderer' => ['soft_break' => "<br>\n"],
    ];

    /** Tags whose value is an address. */
    protected const LINK_TAGS = ['link', 'unsubscribe', 'preferences'];

    /** Tags Pharos draws itself. They need a line of their own; a template saved before 1.6 does without. */
    protected const BLOCK_TAGS = ['timeline', 'earlier'];

    protected const INCIDENT_TAGS = ['brand', 'headline', 'incident', 'status', 'timeline', 'message', 'components', 'link', 'earlier', 'unsubscribe', 'preferences', 'when', 'name'];

    protected const INCIDENT_BODY = <<<'MD'
    {headline}

    # {incident}

    {timeline}

    {message}

    Affects **{components}**

    [View this incident]({link})

    {earlier}
    MD;

    protected const RESOLVED_BODY = <<<'MD'
    {headline}

    # {incident}

    {timeline}

    {message}

    Affected **{components}**

    [View this incident]({link})

    {earlier}
    MD;

    /** @var array<string, array{label: string, tags: list<string>, subject: string, body: string}> */
    protected const TEMPLATES = [
        'subscribe_confirm' => [
            'label' => 'Subscribe confirmation',
            'tags' => ['brand', 'link', 'hours', 'name'],
            'subject' => 'Confirm your subscription to {brand} status updates',
            'body' => <<<'MD'
            # Confirm your subscription

            You asked to be told about incidents on the {brand} status page. Confirm the address and we will mail you when something happens, and when it is fixed.

            [Confirm subscription]({link})

            The link is good for {hours} hours. If you did not ask for this, ignore this mail; the address is forgotten on its own.
            MD,
        ],
        'incident_opened' => [
            'label' => 'Incident opened',
            'tags' => self::INCIDENT_TAGS,
            'subject' => '[{brand}] {incident}: {status}',
            'body' => self::INCIDENT_BODY,
        ],
        'incident_updated' => [
            'label' => 'Incident updated',
            'tags' => self::INCIDENT_TAGS,
            'subject' => '[{brand}] {incident}: {status}',
            'body' => self::INCIDENT_BODY,
        ],
        'incident_resolved' => [
            'label' => 'Incident resolved',
            'tags' => self::INCIDENT_TAGS,
            'subject' => '[{brand}] {incident}: {status}',
            'body' => self::RESOLVED_BODY,
        ],
        'incident_postmortem' => [
            'label' => 'Postmortem',
            'tags' => ['brand', 'incident', 'message', 'components', 'link', 'unsubscribe', 'preferences', 'when', 'name'],
            'subject' => '[{brand}] Postmortem: {incident}',
            'body' => <<<'MD'
            Postmortem

            # {incident}

            Affected **{components}**

            {message}

            [Read it on the status page]({link})
            MD,
        ],
        'maintenance_scheduled' => [
            'label' => 'Maintenance scheduled',
            'tags' => ['brand', 'headline', 'maintenance', 'timeline', 'message', 'components', 'starts', 'ends', 'link', 'unsubscribe', 'preferences', 'name'],
            'subject' => '[{brand}] Scheduled maintenance: {maintenance}',
            'body' => <<<'MD'
            {headline}

            # {maintenance}

            {timeline}

            {message}

            Affects **{components}**

            [View this maintenance]({link})
            MD,
        ],
    ];

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::TEMPLATES);
    }

    /** @return array<string, string> key => label */
    public static function labels(): array
    {
        return array_map(fn ($t) => $t['label'], self::TEMPLATES);
    }

    /** @return list<string> */
    public static function tags(string $key): array
    {
        return array_map(fn ($tag) => '{'.$tag.'}', self::TEMPLATES[$key]['tags']);
    }

    public static function defaultSubject(string $key): string
    {
        return __(self::TEMPLATES[$key]['subject']);
    }

    public static function defaultBody(string $key): string
    {
        return __(self::TEMPLATES[$key]['body']);
    }

    /** Which incident template an update gets: first word, last word, or one in between. */
    public static function forUpdate(IncidentUpdate $update): string
    {
        if ($update->status === IncidentStatus::Resolved) {
            return 'incident_resolved';
        }

        $first = ! $update->incident->updates()->where('id', '<', $update->id)->exists();

        return $first ? 'incident_opened' : 'incident_updated';
    }

    /** The {name} tag: the part before the @, which is as close to a name as a subscriber gets. */
    public static function nameFor(string $email): string
    {
        return Str::before($email, '@') ?: $email;
    }

    public function __construct(protected License $license) {}

    /** Custom wording is part of the Brand pack; without a key the defaults go out. */
    protected function custom(string $setting): ?string
    {
        return $this->license->has(License::FEATURE_BRAND_PACK) ? Setting::get($setting) : null;
    }

    public function subject(string $key): string
    {
        return (string) ($this->custom("mail.template.$key.subject") ?? self::defaultSubject($key));
    }

    public function body(string $key): string
    {
        return (string) ($this->custom("mail.template.$key.body") ?? self::defaultBody($key));
    }

    public function isDefault(string $key): bool
    {
        return Setting::get("mail.template.$key.subject") === null
            && Setting::get("mail.template.$key.body") === null;
    }

    public function save(string $key, string $subject, string $body): void
    {
        Setting::put("mail.template.$key.subject", $subject);
        Setting::put("mail.template.$key.body", str_replace("\r\n", "\n", $body));
    }

    public function reset(string $key): void
    {
        Setting::put("mail.template.$key.subject", null);
        Setting::put("mail.template.$key.body", null);
    }

    /**
     * Subject, HTML and plain text for one template. Tag values arrive as text
     * and stay text; only {message} is Markdown, because the operator wrote it
     * as Markdown. Unknown tags are left as typed.
     *
     * @param  array<string, mixed>  $vars  tag name (without braces) => value; a MailBlock for what Pharos draws
     * @return array{subject: string, html: string, text: string}
     */
    public function render(string $key, array $vars, ?string $subject = null, ?string $body = null): array
    {
        // What Pharos draws comes in as a mark nobody can type, and is put in its place at the very end:
        // a message that holds the word {timeline} stays that message.
        $blocks = [];
        foreach (array_intersect(self::BLOCK_TAGS, self::TEMPLATES[$key]['tags']) as $tag) {
            $block = $vars[$tag] ?? null;
            $vars[$tag] = '';
            if ($block instanceof MailBlock) {
                $blocks[$vars[$tag] = 'block'.bin2hex(random_bytes(12))] = $block;
            }
        }
        $vars = array_map(fn ($v) => str_replace("\r\n", "\n", (string) $v), $vars);
        $frame = self::frame($vars['unsubscribe'] ?? null, $vars['preferences'] ?? null, $vars['home'] ?? null);
        // Not tags either: the frame's own link to the page (personal on a private page), the time it takes
        // so far, the date above the card and the reason this mail came.
        $frame += ['date' => $vars['date'] ?? '', 'why' => $vars['why'] ?? '', 'preheader' => ''];
        $elapsed = $vars['elapsed'] ?? '';
        unset($vars['home'], $vars['date'], $vars['why'], $vars['elapsed']);

        // Not a tag: the state colour is the frame's business, never something to type.
        $tone = (string) ($vars['tone'] ?? '');
        $line = self::TONES[$tone] ?? null;
        unset($vars['tone']);

        $subject = strtr($subject ?? $this->subject($key), self::pairs(array_fill_keys(self::BLOCK_TAGS, '') + $vars, escape: false));
        $markdown = self::substitute(str_replace("\r\n", "\n", $body ?? $this->body($key)), $vars);
        $html = Str::markdown($markdown, self::MARKDOWN);
        if (($vars['message'] ?? '') !== '') {
            // The line an inbox shows behind the subject.
            $frame['preheader'] = Str::limit(preg_replace('/\s+/', ' ', MailMarkup::text(Str::markdown($vars['message'], self::MARKDOWN))), 140);
        }

        $head = null;
        $styled = $html;
        if ($line) {
            ['head' => $head, 'body' => $styled] = MailMarkup::head($html);
            // Only words fit in the head: what Pharos draws is left out there, and is no opening line of its own.
            $head = $head ? array_map(fn (string $part) => trim(str_replace(array_keys($blocks), '', $part)), $head) : null;
            if ($head && ($head['line'] === '' || $head['title'] === '')) {
                [$head, $styled] = [null, $html];
            }
            // Without a heading under it, the status on a line of its own is a label in the state colour.
            $styled = $head ? $styled : MailMarkup::label($styled, $vars['status'] ?? '', $tone, $line);
        }
        $styled = MailMarkup::style(MailMarkup::fact($styled, $vars['components'] ?? ''), $frame['accent'], $line);

        return [
            // A newline in a subject is a header injection; the line is folded instead.
            'subject' => trim(preg_replace('/\s*\n\s*/', ' ', $subject)),
            'html' => view('mail.template', $frame + [
                'head' => $head ? $head + ['elapsed' => $elapsed, 'ground' => MailMarkup::LABELS[$tone][0], 'ink' => MailMarkup::LABELS[$tone][1]] : null,
                'body' => self::place($styled, $blocks, fn (MailBlock $block) => $block->html),
            ])->render(),
            'text' => MailMarkup::text(self::place($html, $blocks, fn (MailBlock $block) => '<p>'.nl2br(e($block->text), false).'</p>'))
                .self::textFoot($frame),
        ];
    }

    /**
     * Puts each block where its mark stands. In the middle of a sentence there is no room for one, so it is left out.
     *
     * @param  array<string, MailBlock>  $blocks  mark => block
     * @param  callable(MailBlock): string  $draw
     */
    protected static function place(string $html, array $blocks, callable $draw): string
    {
        foreach ($blocks as $mark => $block) {
            $html = preg_replace_callback('/<p[^>]*>'.$mark.'<\/p>/', fn () => $draw($block), $html);
            $html = str_replace($mark, '', $html);
        }

        return $html;
    }

    /** @param  array<string, mixed>  $frame */
    protected static function textFoot(array $frame): string
    {
        return "\n\n".($frame['why'] !== '' ? $frame['why']."\n" : '')
            ."{$frame['brand']} ".__('status page').": {$frame['link']}"
            .($frame['unsubscribe'] ? "\n".__('Unsubscribe').": {$frame['unsubscribe']}" : '')
            .($frame['preferences'] ? "\n".__('Email preferences').": {$frame['preferences']}" : '');
    }

    /**
     * "You get this mail because ... follows ...", and the zone its times are in: the offset of $moment,
     * because maintenance next week can be on the other side of summer time.
     */
    public static function why(Subscriber $subscriber, CarbonInterface $moment): string
    {
        $names = ['email' => $subscriber->email, 'brand' => app(Branding::class)->name()];

        return ($subscriber->all_services ?? true
            ? __('You get this mail because :email follows all services of :brand.', $names)
            : trans_choice('You get this mail because :email follows :count service of :brand.|You get this mail because :email follows :count services of :brand.', $subscriber->components()->whereIn('components.id', PublicComponents::query()->select('id'))->count(), $names))
            .' '.__('Times in :zone.', ['zone' => str_replace('UTC+00:00', 'UTC', 'UTC'.$moment->format('P'))]);
    }

    /**
     * What the frame needs. An absolute logo URL, because a mail is read away
     * from the site, and built on the page's configured address rather than
     * url(): that follows the Host header, which a stranger posting the sign
     * up form picks, and would turn the logo into their tracking pixel.
     *
     * @return array{brand: string, accent: string, logo: ?string, link: string, unsubscribe: ?string, preferences: ?string}
     */
    public static function frame(?string $unsubscribe = null, ?string $preferences = null, ?string $home = null): array
    {
        $branding = app(Branding::class);
        $logo = $branding->logoUrl();
        if ($logo === null && $branding->name() === 'Pharos' && ! $branding->creditHidden()) {
            $logo = $branding->builtInAssetPath('pharos-email-logo.png');
        }

        return [
            'brand' => $branding->name(),
            'accent' => $branding->accent(),
            'logo' => $logo ? PageUrls::onPage($logo) : null,
            'link' => $home ?: PageUrls::route('status'),
            'unsubscribe' => $unsubscribe ?: null,
            'preferences' => $preferences ?: null,
        ];
    }

    /**
     * Sample values for the preview and the test mail, so an admin sees a real
     * incident rather than a row of braces.
     *
     * @return array<string, string|int|MailBlock|null>
     */
    public function sample(string $key, User $user): array
    {
        // A preview of a mail subscribers get, so in the zone they get it in.
        return Clock::withInstallationZone(fn () => $this->sampleVars($key, $user));
    }

    /** @return array<string, string|int|MailBlock|null> */
    protected function sampleVars(string $key, User $user): array
    {
        $name = self::nameFor($user->email);
        $why = fn (CarbonInterface $moment) => self::why(new Subscriber(['email' => $user->email, 'all_services' => true]), $moment);

        if ($key === 'subscribe_confirm') {
            return [
                'brand' => self::frame()['brand'],
                'link' => PageUrls::onPage('subscribe/confirm/preview'),
                'hours' => Subscriber::CONFIRM_HOURS,
                'name' => $name,
            ];
        }

        if ($key === 'maintenance_scheduled') {
            $start = Clock::now()->addDays(6)->setTime(22, 0);
            $planned = new Maintenance(['starts_at' => $start, 'ends_at' => $start->copy()->addHours(2)]);

            return [
                'brand' => self::frame()['brand'],
                'maintenance' => 'Database upgrade',
                'message' => "We upgrade the database cluster. **Expect short interruptions** of up to five minutes.\n\n- Websites stay online\n- Mail is queued, not lost",
                'components' => 'Database, Control panel',
                'starts' => $start->translatedFormat('j F Y, H:i'),
                'ends' => $start->copy()->addHours(2)->translatedFormat('j F Y, H:i'),
                'link' => PageUrls::route('status'),
                'unsubscribe' => PageUrls::onPage('unsubscribe/preview'),
                'preferences' => PageUrls::onPage('subscribe/preferences/preview'),
                'name' => $name,
                'why' => $why($start),
                'date' => Clock::now()->translatedFormat('j F Y'),
            ] + MailCourse::forMaintenance($planned, Clock::now());
        }

        if ($key === 'incident_postmortem') {
            return [
                'brand' => self::frame()['brand'],
                'incident' => 'Outbound email delayed',
                'message' => "### What happened\n\nOutbound mail was delayed by up to 20 minutes for an hour.\n\n### Root cause\n\nA full disk on the queue server.\n\n### What we change\n\n- Disk use is watched, with a warning at 80 percent\n- Old queue logs are removed every night",
                'components' => 'Mail, Outbound queue',
                'link' => PageUrls::route('status'),
                'unsubscribe' => PageUrls::onPage('unsubscribe/preview'),
                'preferences' => PageUrls::onPage('subscribe/preferences/preview'),
                'when' => Clock::now()->translatedFormat('j F Y, H:i'),
                'name' => $name,
                'why' => $why(Clock::now()),
                'date' => Clock::now()->translatedFormat('j F Y'),
                'tone' => 'n',
            ];
        }

        // The same sample incident, as far along as this mail is.
        $now = Clock::now();
        $points = array_slice([
            ['status' => IncidentStatus::Investigating, 'at' => $now->copy()->subMinutes($key === 'incident_resolved' ? 15 : 4), 'message' => 'Mail leaves the queue slower than it arrives. We are looking into it.'],
            ['status' => IncidentStatus::Identified, 'at' => $now->copy()->subMinutes($key === 'incident_resolved' ? 11 : 0), 'message' => 'A full disk on the queue server holds the mail up. We are making room.'],
            ['status' => IncidentStatus::Watching, 'at' => $now->copy()->subMinutes(6), 'message' => 'The queue drains again. We keep an eye on it before we close this.'],
            ['status' => IncidentStatus::Resolved, 'at' => $now, 'message' => ''],
        ], 0, ['incident_opened' => 1, 'incident_updated' => 2][$key] ?? 4);
        $last = array_key_last($points);
        $points[$last]['at'] = $now;
        $began = $points[0]['at'];

        return [
            'brand' => self::frame()['brand'],
            'incident' => 'Outbound email delayed',
            'status' => __($points[$last]['status']->label()),
            'message' => $key === 'incident_resolved'
                ? "Outbound mail is **delivered on time** again, and the queue is empty.\n\nNo messages were lost."
                : "We are seeing **delays of up to 20 minutes** on outbound mail while the queue drains.\n\n- Incoming mail is not affected\n- No messages are lost",
            'components' => 'Mail, Outbound queue',
            'link' => PageUrls::route('status'),
            'unsubscribe' => PageUrls::onPage('unsubscribe/preview'),
            'preferences' => PageUrls::onPage('subscribe/preferences/preview'),
            'when' => $now->translatedFormat('j F Y, H:i'), // the customer's zone, like a real notice
            'name' => $name,
            'why' => $why($now),
            'date' => $now->translatedFormat('j F Y'),
        ] + MailCourse::incident($points, $began, null, 'p', StatusTimeline::outageWords('p', '')['start']);
    }

    /** @param  array<string, string>  $vars */
    protected static function substitute(string $body, array $vars): string
    {
        // "Affects {components}" with nothing affected would print "Affects":
        // a line whose only tag is empty is left out altogether.
        foreach ($vars as $tag => $value) {
            if ($value === '') {
                $body = preg_replace('/^[^\n{]*\{'.$tag.'\}[^\n{]*(?:\n|$)/m', '', $body);
            }
        }

        // "> {message}" must quote the whole message, not just its first line:
        // whatever precedes the tag on its line is repeated for every line. A tag of its own per prefix,
        // so the message goes in with all other values: a {tag} typed in it stays as typed.
        $quoted = [];
        if (isset($vars['message'])) {
            $body = preg_replace_callback('/^([ >]+)\{message\}/m', function ($m) use ($vars, &$quoted) {
                $quoted[$tag = '{message|'.$m[1].'}'] = str_replace("\n", "\n".$m[1], $vars['message']);

                return $m[1].$tag;
            }, $body);
        }

        // A link tag written bare in the text becomes an autolink. Escaped like the other
        // values, its dots ended the autolinker at the first word of the host.
        foreach (self::LINK_TAGS as $tag) {
            if (($vars[$tag] ?? '') !== '') {
                $url = str_replace(['<', '>', ' '], ['%3C', '%3E', '%20'], $vars[$tag]);
                $body = preg_replace_callback('/(?<![(<])\{'.$tag.'\}/', fn () => '<'.$url.'>', $body);
            }
        }

        return strtr($body, self::pairs($vars, escape: true) + $quoted);
    }

    /**
     * @param  array<string, string>  $vars
     * @return array<string, string>
     */
    protected static function pairs(array $vars, bool $escape): array
    {
        $pairs = [];
        foreach ($vars as $tag => $value) {
            $pairs['{'.$tag.'}'] = $escape && $tag !== 'message' ? self::escape($value) : $value;
        }

        return $pairs;
    }

    /** Backslash-escapes Markdown punctuation, so a value is printed as typed. */
    protected static function escape(string $value): string
    {
        return preg_replace('/([\\\\`*_{}\[\]()#+\-.!<>|~])/', '\\\\$1', $value);
    }
}
