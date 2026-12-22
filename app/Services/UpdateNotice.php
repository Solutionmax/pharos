<?php

namespace App\Services;

use App\Models\Setting;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * How loudly this installation should be told about the release it is behind on.
 * One answer for the banner in the layout, the dot in the menu and the Updates
 * screen, so the three can never disagree.
 *
 *   required     the manifest names a security fix this install does not have yet,
 *                and says installing it cannot wait
 *   recommended  the same, less urgent
 *   available    something newer exists, nothing more
 *
 * A security block is about the version that closes the issue (fixed_in), not
 * about the newest release: a later ordinary release carries the block forward,
 * and an install still below fixed_in keeps its level until it has moved past it.
 */
class UpdateNotice
{
    public const REQUIRED = ReleaseSecurity::REQUIRED;

    public const RECOMMENDED = ReleaseSecurity::RECOMMENDED;

    public const AVAILABLE = 'available';

    /** What the host runs to update a container install; a command, so never translated. */
    public const DOCKER_COMMAND = 'docker compose pull && docker compose up -d';

    public function __construct(protected Updater $updater, protected SelfUpdater $selfUpdater) {}

    /**
     * What is known about the newer release, or null when there is none.
     *
     * @return array{level:string,version:string,current:string,security:array{fixed_in:string,level:string,summary:string,advisories:list<array{id:string,package:?string,title:string,impact:string,severity:string}>}|null}|null
     */
    public function state(): ?array
    {
        $latest = $this->updater->latest();
        $version = $latest['version'] ?? null;
        $current = $this->updater->current();

        if (! is_string($version) || ! version_compare($version, $current, '>')) {
            return null;
        }

        // Read again rather than trusted from the cache: a block that is off in
        // any way counts as absent, and the release as an ordinary one.
        $security = ReleaseSecurity::parse($latest['security'] ?? null, $version);

        if ($security !== null && ! version_compare($current, $security['fixed_in'], '<')) {
            $security = null;
        }

        return [
            'level' => $security['level'] ?? self::AVAILABLE,
            'version' => $version,
            'current' => $current,
            'security' => $security,
        ];
    }

    public function level(): ?string
    {
        return $this->state()['level'] ?? null;
    }

    /**
     * The dot on the Updates menu entry. It follows the level and does not go
     * away when the banner is hidden: that is what keeps the update from being forgotten.
     *
     * @return array{level:string,label:string}|null
     */
    public function dot(): ?array
    {
        $level = $this->level();

        return $level === null ? null : [
            'level' => $level,
            'label' => match ($level) {
                self::REQUIRED => __('Security update available'),
                self::RECOMMENDED => __('Recommended update available'),
                default => __('Update available'),
            },
        ];
    }

    /**
     * The banner for this person on this screen, or null. Only for someone who
     * may open Updates, never on Updates itself (that screen says it all), and
     * never more than one.
     *
     * @return array{level:string,version:string,current:string,summary:?string,severity:?string,dismiss_id:?string,self_update:bool,managed:bool}|null
     */
    public function banner(?User $user, Request $request): ?array
    {
        if ($user === null || ! $user->isAdmin() || self::onUpdatesScreen($request)) {
            return null;
        }

        $state = $this->state();

        if ($state === null) {
            return null;
        }

        // Required is shown whatever was hidden before: no id switches it off.
        $dismissId = $state['level'] === self::REQUIRED ? null : self::dismissId($state['level'], $state['version']);

        if ($dismissId !== null && $user->hasDismissed($dismissId)) {
            return null;
        }

        $managed = $this->updater->managed();
        // With the updater service of compose.yaml a Docker install has an Install button too.
        $hostReady = $managed && $this->updater->hostUpdaterReady();

        return [
            'level' => $state['level'],
            'version' => $state['version'],
            'current' => $state['current'],
            'summary' => $state['security']['summary'] ?? null,
            'severity' => $state['security'] !== null ? ReleaseSecurity::highestSeverity($state['security']) : null,
            'dismiss_id' => $dismissId,
            'self_update' => (! $managed && $this->selfUpdater->canWrite()) || $hostReady,
            'managed' => $managed && ! $hostReady,
        ];
    }

    /**
     * The end of security support the newest manifest names (CRA art. 13(19)), or
     * null when it names none. Read again rather than trusted from the cache.
     * Support lasts to the end of that month, UTC.
     *
     * @return array{until:string,month:string,ended:bool}|null
     */
    public function support(): ?array
    {
        $until = Updater::supportUntil($this->updater->latest()['support_until'] ?? Setting::get(Updater::SUPPORT_KEY));

        if ($until === null) {
            return null;
        }

        // Never a 500 on every admin screen over one field of a manifest.
        try {
            $end = CarbonImmutable::createFromFormat('!Y-m', $until, 'UTC')->endOfMonth();
        } catch (\Throwable) {
            return null;
        }

        return [
            'until' => $until,
            'month' => $end->locale(app()->getLocale())->translatedFormat('F Y'),
            'ended' => now()->greaterThan($end),
        ];
    }

    /**
     * The notice once security support has ended, on the screens where the update
     * banner would be. It gives way to an update banner (never more than one), and
     * can be hidden per person. ponytail: one date for every version, from the newest
     * manifest; a date per release line when an older line ends before the newest.
     *
     * @return array{until:string,month:string,ended:bool,current:string,dismiss_id:string}|null
     */
    public function supportBanner(?User $user, Request $request): ?array
    {
        if ($user === null || ! $user->isAdmin() || self::onUpdatesScreen($request)) {
            return null;
        }

        $support = $this->support();

        if ($support === null || ! $support['ended']) {
            return null;
        }

        $dismissId = 'update.support-ended.'.$support['until'];

        return $user->hasDismissed($dismissId) ? null : $support + ['current' => $this->updater->current(), 'dismiss_id' => $dismissId];
    }

    /**
     * Level and version in one id, kept with the user's hidden notes. A newer
     * release, or the same release turning into a security one, is a different
     * id and so shows again. Shaped for the notes route: [a-z0-9.-]+
     */
    public static function dismissId(string $level, string $version): string
    {
        $slug = trim((string) preg_replace('/[^a-z0-9.-]+/', '-', Str::lower($version)), '-.');

        return 'update.'.$level.'.'.Str::limit($slug !== '' ? $slug : 'unknown', 40, '');
    }

    protected static function onUpdatesScreen(Request $request): bool
    {
        $name = (string) preg_replace('/^page\./', '', (string) $request->route()?->getName());

        return Str::is('admin.updates*', $name);
    }
}
