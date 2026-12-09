<?php

namespace App\Services;

use App\Enums\IncidentStatus;
use App\Models\IncidentUpdate;
use App\Models\Setting;
use App\Models\Subscriber;
use App\Models\User;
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

    protected const INCIDENT_TAGS = ['brand', 'incident', 'status', 'message', 'components', 'link', 'unsubscribe', 'preferences', 'when', 'name'];

    protected const INCIDENT_BODY = <<<'MD'
    {status}

    # {incident}

    Affects **{components}**

    > {message}

    {when}

    [View status page]({link})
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
            'body' => self::INCIDENT_BODY,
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
            'tags' => ['brand', 'maintenance', 'message', 'components', 'starts', 'ends', 'link', 'unsubscribe', 'preferences', 'name'],
            'subject' => '[{brand}] Scheduled maintenance: {maintenance}',
            'body' => <<<'MD'
            Scheduled maintenance

            # {maintenance}

            From **{starts}** until **{ends}**

            Affects **{components}**

            > {message}

            [View status page]({link})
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
     * @param  array<string, mixed>  $vars  tag name (without braces) => value
     * @return array{subject: string, html: string, text: string}
     */
    public function render(string $key, array $vars, ?string $subject = null, ?string $body = null): array
    {
        $vars = array_map(fn ($v) => str_replace("\r\n", "\n", (string) $v), $vars);
        $frame = self::frame($vars['unsubscribe'] ?? null, $vars['preferences'] ?? null, $vars['home'] ?? null);
        // Not a tag either: the frame's own link to the page, personal on a private page.
        unset($vars['home']);

        // Not a tag: the state colour is the frame's business, never something to type.
        $tone = (string) ($vars['tone'] ?? '');
        $line = self::TONES[$tone] ?? null;
        unset($vars['tone']);

        $subject = strtr($subject ?? $this->subject($key), self::pairs($vars, escape: false));
        $markdown = self::substitute(str_replace("\r\n", "\n", $body ?? $this->body($key)), $vars);
        $html = Str::markdown($markdown, self::MARKDOWN);

        // What this mail reports, on a line of its own: the status, or the opening line of the built in
        // wording ("Scheduled maintenance"). It becomes a label in the state colour, as on the status page.
        $label = $vars['status'] ?? Str::before(self::defaultBody($key), "\n");

        $footer = "\n\n{$frame['brand']} ".__('status page').": {$frame['link']}"
            .($frame['unsubscribe'] ? "\n".__('Unsubscribe').": {$frame['unsubscribe']}" : '')
            .($frame['preferences'] ? "\n".__('Manage subscription').": {$frame['preferences']}" : '');

        return [
            // A newline in a subject is a header injection; the line is folded instead.
            'subject' => trim(preg_replace('/\s*\n\s*/', ' ', $subject)),
            'html' => view('mail.template', $frame + ['tone' => $line, 'body' => MailMarkup::style($line ? MailMarkup::label($html, $label, $tone, $line) : $html, $frame['accent'], $line)])->render(),
            'text' => MailMarkup::text($html).$footer,
        ];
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
     * @return array<string, string|int>
     */
    public function sample(string $key, User $user): array
    {
        // A preview of a mail subscribers get, so in the zone they get it in.
        return Clock::withInstallationZone(fn () => $this->sampleVars($key, $user));
    }

    /** @return array<string, string|int> */
    protected function sampleVars(string $key, User $user): array
    {
        $name = self::nameFor($user->email);

        if ($key === 'subscribe_confirm') {
            return [
                'brand' => self::frame()['brand'],
                'link' => PageUrls::onPage('subscribe/confirm/preview'),
                'hours' => Subscriber::CONFIRM_HOURS,
                'name' => $name,
            ];
        }

        if ($key === 'maintenance_scheduled') {
            $start = Clock::now()->addDay()->setTime(22, 0);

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
                'tone' => 'm',
            ];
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
                'tone' => 'n',
            ];
        }

        $status = match ($key) {
            'incident_opened' => IncidentStatus::Investigating,
            'incident_resolved' => IncidentStatus::Resolved,
            default => IncidentStatus::Identified,
        };

        return [
            'brand' => self::frame()['brand'],
            'incident' => 'Outbound email delayed',
            'status' => $status->label(),
            'message' => "We are seeing **delays of up to 20 minutes** on outbound mail while the queue drains.\n\n- Incoming mail is not affected\n- No messages are lost",
            'components' => 'Mail, Outbound queue',
            'link' => PageUrls::route('status'),
            'unsubscribe' => PageUrls::onPage('unsubscribe/preview'),
            'preferences' => PageUrls::onPage('subscribe/preferences/preview'),
            'when' => Clock::now()->translatedFormat('j F Y, H:i'), // the customer's zone, like a real notice
            'name' => $name,
            'tone' => $key === 'incident_resolved' ? 'ok' : 'p',
        ];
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
        // whatever precedes the tag on its line is repeated for every line.
        if (isset($vars['message'])) {
            $body = preg_replace_callback(
                '/^([ >]+)\{message\}/m',
                fn ($m) => $m[1].str_replace("\n", "\n".$m[1], $vars['message']),
                $body,
            );
        }

        // A link tag written bare in the text becomes an autolink. Escaped like the other
        // values, its dots ended the autolinker at the first word of the host.
        foreach (self::LINK_TAGS as $tag) {
            if (($vars[$tag] ?? '') !== '') {
                $url = str_replace(['<', '>', ' '], ['%3C', '%3E', '%20'], $vars[$tag]);
                $body = preg_replace_callback('/(?<![(<])\{'.$tag.'\}/', fn () => '<'.$url.'>', $body);
            }
        }

        return strtr($body, self::pairs($vars, escape: true));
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
