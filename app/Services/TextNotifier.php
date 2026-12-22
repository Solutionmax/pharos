<?php

namespace App\Services;

use App\Enums\IncidentStatus;
use App\Enums\TextOutcome;
use App\Models\Incident;
use App\Models\IncidentUpdate;
use App\Models\TextNotification;
use App\Models\TextRecipient;
use Illuminate\Database\Eloquent\Builder;

/**
 * Texts in two halves, like subscriber mail: an incident update queues, and
 * pharos:notify sends. The difference is in the doubt. A second mail is a
 * nuisance, a second text costs money: a text is claimed before the call to
 * Twilio, and only what certainly did not leave is ever tried again. A run
 * that dies in between leaves that one text unsent.
 */
class TextNotifier
{
    /** Texts per page per run. */
    public const BATCH_SIZE = 100;

    /** Seconds a run may spend on texts; the rest waits for the next one. */
    public const RUN_SECONDS = 100;

    /** Tries for a text that certainly did not leave. */
    public const MAX_ATTEMPTS = 3;

    private const INSERT_CHUNK = 500;

    private const NO_LINE = 'Twilio could not be reached';

    public function __construct(private TextBody $body, private TextBudget $budget, private Twilio $twilio) {}

    /** Queues a text for the two moments that get one. */
    public function queue(IncidentUpdate $update): void
    {
        $incident = $update->incident;
        $kind = $this->moment($update);
        if ($kind === null || $incident?->visibility !== 'public' || ! $this->sending()) {
            return;
        }

        $this->people()->about($incident)->select('id')->chunkById(self::INSERT_CHUNK, function ($people) use ($incident, $kind) {
            // insertOrIgnore: the unique index holds one row per person per moment.
            TextNotification::insertOrIgnore($people->map(fn (TextRecipient $person) => [
                'status_page_id' => app(PageContext::class)->id(),
                'text_recipient_id' => $person->id,
                'incident_id' => $incident->id,
                'kind' => $kind,
                'created_at' => now(),
                'updated_at' => now(),
            ])->all());
        });
    }

    /** For someone an administrator added; it waits while texts are off. */
    public function welcome(TextRecipient $person): void
    {
        TextNotification::create(['text_recipient_id' => $person->id, 'kind' => TextNotification::WELCOME]);
    }

    /** Sends what is waiting, page by page. Returns [sent, not sent]. @return array{int, int} */
    public function sendPending(): array
    {
        $total = [0, 0];
        $deadline = microtime(true) + self::RUN_SECONDS;
        $pages = TextNotification::withoutGlobalScope('status_page')->whereNull('started_at')->distinct()->pluck('status_page_id');

        foreach ($pages as $pageId) {
            [$sent, $failed] = app(PageContext::class)->run((int) $pageId, fn () => $this->sendPage($deadline));
            $total = [$total[0] + $sent, $total[1] + $failed];
        }
        $this->budget->mailAdministrators();

        return $total;
    }

    /** What was queued about incidents and never went out is not sent later. */
    public function dropWaiting(): void
    {
        $this->waiting()->where('kind', '!=', TextNotification::WELCOME)->update(['started_at' => now(), 'error' => 'Skipped: texts are off or the page is not public']);
    }

    /** @return array{int, int} */
    private function sendPage(float $deadline): array
    {
        if (! $this->sending()) {
            $this->dropWaiting();

            return [0, 0];
        }

        $counts = [0, 0];
        // News first: a welcome can wait for the next run.
        $rows = $this->waiting()->with(['recipient', 'incident'])
            ->orderByRaw("case when kind = 'welcome' then 1 else 0 end")->orderBy('id')->limit(self::BATCH_SIZE)->get();
        foreach ($rows as $row) {
            if (microtime(true) >= $deadline) {
                break;
            }
            $sent = $this->send($row);
            if ($sent !== null) {
                $counts[$sent ? 0 : 1]++;
            }
            // Out of reach for one is out of reach for all: they keep their tries for the next run.
            if ($row->error === self::NO_LINE) {
                break;
            }
        }

        return $counts;
    }

    /** True when it went out, false when it did not, null when there was nothing to send. */
    private function send(TextNotification $row): ?bool
    {
        // Open again before the text left: its end is still to come, and gets a row of its own then.
        if ($row->kind === TextNotification::RESOLVED && $row->incident?->status !== IncidentStatus::Resolved) {
            $row->newQuery()->whereKey($row->id)->whereNull('started_at')->delete();

            return null;
        }
        if (! $this->claim($row)) {
            return null;
        }

        $person = $row->recipient;
        if ($person === null || ! $this->wanted($row, $person)) {
            return $this->close($row, 'Skipped: no longer wanted, or no longer public');
        }
        $month = $this->budget->take($person->isChosen());
        if ($month === null) {
            return $this->close($row, 'Not sent: the monthly limit is reached');
        }

        return $this->settle($row, $person, $month, $this->deliver($row, $person));
    }

    private function deliver(TextNotification $row, TextRecipient $person): TextOutcome
    {
        try {
            $to = $person->phone;
            $text = match ($row->kind) {
                TextNotification::REPORTED => $this->body->reported($row->incident),
                TextNotification::RESOLVED => $this->body->resolved($row->incident),
                default => $this->body->welcome(),
            };
        } catch (\Throwable $e) {
            // Nothing left yet: an unreadable number (another APP_KEY) stays unreadable.
            report($e);

            return TextOutcome::Refused;
        }

        return $this->twilio->send($to, $text);
    }

    private function settle(TextNotification $row, TextRecipient $person, string $month, TextOutcome $outcome): bool
    {
        if (! in_array($outcome, [TextOutcome::Sent, TextOutcome::Unknown], true)) {
            $this->budget->give($month);
        }

        switch ($outcome) {
            case TextOutcome::Sent:
                $row->forceFill(['sent_at' => now(), 'error' => null])->save();
                // It was accepted, so they texted START.
                if ($person->isStopped()) {
                    $person->forceFill(['stopped_at' => null])->save();
                }

                return true;
            case TextOutcome::Stopped:
                $person->forceFill(['stopped_at' => $person->stopped_at ?? now()])->save();
                $this->close($row, 'Answered STOP');

                return false;
            case TextOutcome::NotSent:
                $again = $row->attempts < self::MAX_ATTEMPTS;
                $row->forceFill(['started_at' => $again ? null : $row->started_at, 'error' => self::NO_LINE])->save();

                return false;
            case TextOutcome::Refused:
                $this->close($row, trim('Refused by Twilio '.$this->twilio->lastError()));

                return false;
            case TextOutcome::Unknown:
                $this->close($row, 'No answer from Twilio; not sent again, as it may have gone out');

                return false;
        }
    }

    /** Whoever changes the row from waiting to started sends it; nobody else does. */
    private function claim(TextNotification $row): bool
    {
        $now = now();
        $won = $row->newQuery()->whereKey($row->id)->whereNull('started_at')
            ->update(['started_at' => $now, 'attempts' => $row->attempts + 1]) === 1;
        $row->forceFill(['started_at' => $now, 'attempts' => $row->attempts + 1])->syncOriginal();

        return $won;
    }

    /** Everything that was true when it was queued, asked again. */
    private function wanted(TextNotification $row, TextRecipient $person): bool
    {
        if ($row->kind === TextNotification::WELCOME) {
            return $person->enabled;
        }
        $incident = $row->incident;

        return $incident instanceof Incident
            && $incident->visibility === 'public'
            // Over before anyone was told: the text about the end says it all.
            && ! ($row->kind === TextNotification::REPORTED && $incident->status === IncidentStatus::Resolved)
            && $this->people()->about($incident)->whereKey($person->id)->exists();
    }

    private function close(TextNotification $row, string $why): null
    {
        $row->forceFill(['error' => $why])->save();

        return null;
    }

    private function moment(IncidentUpdate $update): ?string
    {
        $before = IncidentUpdate::query()->where('incident_id', $update->incident_id)->where('id', '<', $update->id)->latest('id')->first();

        return match (true) {
            // A note on what was over already is no news: it can be months old.
            $update->status === IncidentStatus::Resolved => $before?->status === IncidentStatus::Resolved ? null : TextNotification::RESOLVED,
            $before === null => TextNotification::REPORTED,
            default => null,
        };
    }

    /** Texts are on, on a page people can see. */
    private function sending(): bool
    {
        $page = app(PageContext::class)->page();

        return TextChannel::on() && $page->is_published && $page->archived_at === null;
    }

    /**
     * Who gets texts now. Someone who answered STOP is in it: Twilio sends them
     * nothing, and the first text it accepts again shows that they came back.
     *
     * @return Builder<TextRecipient>
     */
    private function people(): Builder
    {
        return TextRecipient::query()->where('enabled', true)
            ->when(! TextChannel::everyone(), fn (Builder $q) => $q->whereNotNull('text_group_id'));
    }

    /** @return Builder<TextNotification> */
    private function waiting(): Builder
    {
        return TextNotification::query()->whereNull('started_at');
    }
}
