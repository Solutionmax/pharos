<?php

namespace App\Services;

use App\Enums\ComponentStatus;
use App\Enums\IncidentStatus;
use App\Models\IncidentUpdate;
use App\Models\Maintenance;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

/**
 * What a mail tells next to the message itself: the sentence in the head, the course
 * as a line (one stretch per state, as on the status page) and the messages before
 * this one. Everything up to the moment of the mail, never what came after it.
 *
 * @phpstan-type Point array{status: IncidentStatus, at: CarbonInterface, message: string}
 */
class MailCourse
{
    /** Stretches on the line. A longer course keeps its start and its last ones. */
    private const STRETCHES = 6;

    /** Older messages in the mail, and characters of each: Gmail cuts a mail off at 102 kB. */
    private const EARLIER = 5;

    private const EXCERPT = 400;

    /** The sentence in the head has to be true for every incident in that state: Pharos writes it, not the operator. */
    public static function headline(IncidentStatus $status, string $duration): string
    {
        return match ($status) {
            IncidentStatus::Investigating => __('We are investigating'),
            IncidentStatus::Identified => __('We found the cause'),
            IncidentStatus::Watching => __('We are watching the recovery'),
            IncidentStatus::Resolved => __('Resolved after :duration', ['duration' => $duration]),
        };
    }

    /**
     * The status sets the colour: resolved green, monitoring blue (a red "Monitoring" read as a
     * step back). While it is investigated or identified, the impact: major red, the rest orange.
     */
    public static function tone(IncidentStatus $status, string $impact): string
    {
        return match ($status) {
            IncidentStatus::Resolved => 'ok',
            IncidentStatus::Watching => 'm',
            default => $impact,
        };
    }

    /**
     * The tags and the frame values of one incident mail.
     *
     * @return array{headline: string, elapsed: string, tone: string, timeline: MailBlock, earlier: ?MailBlock}
     */
    public static function forUpdate(IncidentUpdate $update): array
    {
        $incident = $update->incident;
        $points = $incident->updates()->reorder('id')->where('id', '<=', $update->id)->get()
            ->map(fn (IncidentUpdate $u) => ['status' => $u->status, 'at' => $u->created_at, 'message' => (string) $u->message])->all();

        return self::incident(
            $points,
            $incident->occurred_at,
            // The end the operator set, unless it was opened again since: then that is the end of a later course.
            $update->status === IncidentStatus::Resolved && $incident->updates()->reorder()->where('id', '>', $update->id)->where('status', '!=', IncidentStatus::Resolved)->doesntExist() ? $incident->resolved_at : null,
            $incident->worstStatus() === ComponentStatus::MajorOutage ? 'b' : 'p',
            StatusTimeline::outageWords(StatusTimeline::tone($incident), '')['start'],
        );
    }

    /**
     * @param  non-empty-list<Point>  $points  oldest first; the last one is the message of this mail
     * @return array{headline: string, elapsed: string, tone: string, timeline: MailBlock, earlier: ?MailBlock}
     */
    public static function incident(array $points, CarbonInterface $began, ?CarbonInterface $ended, string $impact, string $startWord): array
    {
        $last = $points[array_key_last($points)];
        $over = $last['status'] === IncidentStatus::Resolved;

        // One stretch per state: a second message in the same state does not start a new one.
        $stretches = [];
        foreach ($points as $point) {
            if ($stretches === [] || end($stretches)['status'] !== $point['status']) {
                $stretches[] = ['status' => $point['status'], 'at' => $point['at']];
            }
        }
        $end = $last['at'];
        if ($over) {
            $closing = array_pop($stretches);
            $end = $ended ?? $closing['at'];
        }
        // Reported when it was over already: the line runs from its start all the same.
        $stretches = $stretches ?: [['status' => IncidentStatus::Investigating, 'at' => $began]];
        if ($began->lt($stretches[0]['at'])) {
            $stretches[0]['at'] = $began;
        }
        if (count($stretches) > self::STRETCHES) {
            $stretches = [$stretches[0], ...array_slice($stretches, 1 - self::STRETCHES)];
        }

        $duration = StatusTimeline::duration(StatusTimeline::minutes($began, $end));
        $elapsed = ! $over && $began->diffInMinutes($last['at'], true) >= 1 ? __(':duration so far', ['duration' => $duration]) : '';

        return [
            'headline' => self::headline($last['status'], $duration),
            'elapsed' => $elapsed,
            'tone' => self::tone($last['status'], $impact),
            'timeline' => self::line($stretches, $end, $over, $impact, $startWord, $elapsed),
            'earlier' => self::earlier(array_slice($points, 0, -1), $last['at'], $impact),
        ];
    }

    /** @param  non-empty-list<array{status: IncidentStatus, at: CarbonInterface}>  $stretches */
    private static function line(array $stretches, CarbonInterface $end, bool $over, string $impact, string $startWord, string $elapsed): MailBlock
    {
        $count = count($stretches);
        $seconds = [];
        foreach ($stretches as $i => $stretch) {
            $seconds[] = max(0, $stretch['at']->diffInSeconds($stretches[$i + 1]['at'] ?? $end, false));
        }
        // What is still open has no length yet: it gets a fixed share, so its dot stays where there is room for its time.
        $open = [1 => 100, 2 => 60, 3 => 42][$count] ?? 34;
        $widths = $over ? self::widths($seconds, 100) : [...self::widths(array_slice($seconds, 0, -1), 100 - $open), $open];

        $columns = [];
        foreach ($stretches as $i => $stretch) {
            $first = $i === 0;
            $current = ! $over && $i === $count - 1;
            $columns[] = [
                'width' => $widths[$i],
                'tone' => self::tone($stretch['status'], $impact),
                'current' => $current,
                'ahead' => $current ? '#c5cfdb' : null,
                'above' => $first ? $startWord : '',
                'below' => $first || $current ? StatusTimeline::clock($stretch['at'], $end) : '',
            ];
        }
        $close = $over
            ? ['tone' => 'ok', 'current' => true, 'above' => __('Back online'), 'below' => StatusTimeline::clock($end, $stretches[0]['at'])]
            : ['tone' => null, 'current' => false, 'above' => '', 'below' => __('still open')];

        $began = $stretches[0]['at']->translatedFormat('j F Y, H:i');

        return new MailBlock(
            view('mail.parts.line', ['columns' => $columns, 'close' => $close])->render(),
            $over
                ? __('From :start until :end', ['start' => $began, 'end' => $end->translatedFormat('j F Y, H:i')])
                : __('Since :time', ['time' => $began]).($elapsed === '' ? '' : ', '.$elapsed),
        );
    }

    /**
     * Shares of the line by how long each stretch lasted, with a floor so that a short one still shows.
     *
     * @param  list<float|int>  $seconds
     * @return list<int>
     */
    private static function widths(array $seconds, int $total): array
    {
        if ($seconds === []) {
            return [];
        }
        $floor = 0.6 * $total / count($seconds);
        $sum = array_sum($seconds);

        return array_map(fn ($s) => (int) round($floor + ($sum > 0 ? 0.4 * $total * $s / $sum : 0.4 * $total / count($seconds))), $seconds);
    }

    /** @param  list<Point>  $points  oldest first */
    private static function earlier(array $points, CarbonInterface $now, string $impact): ?MailBlock
    {
        if ($points === []) {
            return null;
        }
        $rows = array_map(fn (array $point) => [
            'status' => __($point['status']->label()),
            'ink' => MailMarkup::LABELS[self::tone($point['status'], $impact)][1],
            'time' => StatusTimeline::clock($point['at'], $now),
            // Text on purpose: a headline or a table in an older message would shout over the newest one.
            'message' => Str::limit(MailMarkup::text(Str::markdown($point['message'], MailTemplates::MARKDOWN)), self::EXCERPT),
        ], array_reverse(array_slice($points, -self::EARLIER)));
        $rest = max(0, count($points) - self::EARLIER);
        $more = $rest === 0 ? '' : trans_choice(':count earlier message is on the status page.|:count earlier messages are on the status page.', $rest);

        return new MailBlock(
            view('mail.parts.earlier', ['rows' => $rows, 'more' => $more])->render(),
            implode("\n\n", array_filter([...array_map(fn (array $r) => $r['status'].', '.$r['time']."\n".$r['message'], $rows), $more])),
        );
    }

    /** @return array{headline: string, elapsed: string, tone: string, timeline: MailBlock} */
    public static function forMaintenance(Maintenance $maintenance, CarbonInterface $now): array
    {
        $start = $maintenance->starts_at;
        $end = $maintenance->ends_at;
        $days = StatusTimeline::daysUntil($start, $now);
        // Midnight right after the start needs no date; any later one does.
        $sameNight = $end->isSameDay($start) || ($end->format('H:i') === '00:00' && $end->lte($start->copy()->addDay()));
        $columns = [[
            'width' => 54, 'tone' => 'm', 'current' => true, 'ahead' => null,
            'above' => StatusTimeline::duration(StatusTimeline::minutes($start, $end)),
            'below' => $days > 0 ? $start->translatedFormat('j M, H:i') : $start->format('H:i'),
        ]];
        if ($start->gt($now)) {
            array_unshift($columns, ['width' => 46, 'tone' => null, 'current' => false, 'ahead' => '#9cc7fb', 'above' => '', 'below' => __('Today')]);
        }

        return [
            'headline' => __('Maintenance on :date', ['date' => $start->translatedFormat('j F')]),
            'elapsed' => $days > 0 ? trans_choice('in :count day|in :count days', $days) : '',
            'tone' => 'm',
            'timeline' => new MailBlock(
                view('mail.parts.line', ['columns' => $columns, 'close' => ['tone' => 'm', 'current' => false, 'above' => '', 'below' => $sameNight ? $end->format('H:i') : $end->translatedFormat('j M, H:i')]])->render(),
                __('From :start until :end', ['start' => $start->translatedFormat('j F Y, H:i'), 'end' => $end->translatedFormat('j F Y, H:i')]),
            ),
        ];
    }
}
