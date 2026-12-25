<?php

namespace App\Modules\Project\Application\Sprints;

use App\Modules\Project\Infrastructure\Persistence\Models\Sprint;
use App\Modules\Project\Infrastructure\Persistence\Models\SprintTaskEvent;
use Carbon\CarbonImmutable;
use DateTimeZone;
use IntlTimeZone;
use InvalidArgumentException;

/**
 * The burndown of a sprint: its tasks, and those still to do (neither DONE nor CANCELLED), at the end of each of its days.
 * Added up from sprint_task_events, never from the tasks as they are now, so a task done again or taken out does not change
 * the days before. Runs inside the tenant context; it counts all the tasks of the sprint, whatever the caller's task.view
 * reaches.
 *
 * - The days are those of the sprint, first to last, in the time zone given. What happened before the first day (a sprint
 *   started early) is in the first; what happens after the last is only in the totals.
 * - A day has numbers from the day the sprint started to today, or to the day it was completed; the others have null.
 * - The ideal line goes from what was to do when the sprint started down to 0 at the end of the last day, by the same step
 *   every day.
 *
 * PHP works out when each day ends and PostgreSQL only sorts the events between those moments: the two do not know the same
 * time zone names.
 */
final class SprintBurndown
{
    /**
     * The time zones with a name of three letters, as the tz database has them today; it adds no more of them. Newer servers
     * do not list them, PHP takes them for abbreviations without summer time, and ICU also knows CST, IST and others, which
     * each mean several places.
     */
    private const OF_THREE_LETTERS = [
        'CET' => 'Europe/Brussels',
        'EET' => 'Europe/Athens',
        'EST' => 'America/Panama',
        'HST' => 'Pacific/Honolulu',
        'MET' => 'Europe/Brussels',
        'MST' => 'America/Phoenix',
        'PRC' => 'Asia/Shanghai',
        'ROC' => 'Asia/Taipei',
        'ROK' => 'Asia/Seoul',
        'UCT' => 'UTC',
        'WET' => 'Europe/Lisbon',
    ];

    /**
     * The name PHP has for a time zone, from the name a client has for it; null when there is no such time zone. An old name
     * (browsers in Vietnam may still say Asia/Saigon) becomes the current one: not every server knows the old ones.
     */
    public static function timezone(string $name): ?string
    {
        // Where PHP reads the time zones of the system it also lists the files beside them (leapseconds), and ICU reads a name
        // only up to a NUL.
        if (preg_match('~^[A-Z][\w+-]*(/[\w+-]+)*$~D', $name) !== 1) {
            return null;
        }

        $current = strlen($name) === 3 ? self::OF_THREE_LETTERS[$name] ?? null : IntlTimeZone::getIanaID($name);
        $known = DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC);

        return match (true) {
            in_array($current, $known, true) => $current,
            in_array($name, $known, true) => $name,
            default => null,
        };
    }

    /**
     * @param  string  $timezone  as the client calls it, and as the answer does
     * @return array{sprint_id: string, timezone: string, total: int|null, remaining: int|null, days: list<array{date: string, total: int|null, remaining: int|null, ideal: float|null}>}
     */
    public function of(Sprint $sprint, string $timezone): array
    {
        $zone = self::timezone($timezone) ?? throw new InvalidArgumentException('Unknown time zone.');
        $days = [];
        for ($day = $sprint->start_date->toImmutable(); $day->lte($sprint->end_date); $day = $day->addDay()) {
            $days[] = $day->toDateString();
        }

        $started = $sprint->started_at?->toImmutable();
        if ($started === null) {
            return $this->answer($sprint, $timezone, null, null, array_map(fn (string $day): array => self::day($day), $days));
        }

        $changes = $this->changes($sprint, $days, $zone);
        $atStart = (int) SprintTaskEvent::query()->where('project_id', $sprint->project_id)->where('sprint_id', $sprint->id)->where('occurred_at', '<=', $started->format('Y-m-d H:i:s.uP'))->sum('remaining_delta');
        $from = $started->setTimezone($zone)->toDateString();
        $to = ($sprint->completed_at?->toImmutable() ?? CarbonImmutable::now())->setTimezone($zone)->toDateString();

        [$total, $remaining, $rows, $count] = [0, 0, [], count($days)];
        foreach ($days as $i => $day) {
            $total += $changes[$i]['total'] ?? 0;
            $remaining += $changes[$i]['remaining'] ?? 0;
            $known = $from <= $day && $day <= $to;
            $rows[] = self::day($day, $known ? $total : null, $known ? $remaining : null, round($atStart * ($count - $i - 1) / $count, 2));
        }

        return $this->answer($sprint, $timezone, $total + ($changes[$count]['total'] ?? 0), $remaining + ($changes[$count]['remaining'] ?? 0), $rows);
    }

    /**
     * The changes of each day, by its number from 0; those after the last day have the number after it.
     *
     * @param  list<string>  $days
     * @return array<int, array{total: int, remaining: int}>
     */
    private function changes(Sprint $sprint, array $days, string $zone): array
    {
        // The next midnight read from its own date, not a day added to this one: where the clock goes forward at midnight a day
        // begins at 1:00, and the hour would stay with all the days after it.
        $ends = array_map(fn (string $day): string => CarbonImmutable::parse(CarbonImmutable::parse($day)->addDay()->toDateString(), $zone)->utc()->format('Y-m-d H:i:sP'), $days);
        $rows = SprintTaskEvent::query()
            ->where('project_id', $sprint->project_id)
            ->where('sprint_id', $sprint->id)
            ->selectRaw('width_bucket(occurred_at, ?::timestamptz[]) AS day, sum(total_delta) AS total, sum(remaining_delta) AS remaining', ['{'.implode(',', $ends).'}'])
            ->groupBy('day')
            ->toBase()
            ->get();

        $changes = [];
        foreach ($rows as $row) {
            $changes[(int) $row->day] = ['total' => (int) $row->total, 'remaining' => (int) $row->remaining];
        }

        return $changes;
    }

    /**
     * @return array{date: string, total: int|null, remaining: int|null, ideal: float|null}
     */
    private static function day(string $day, ?int $total = null, ?int $remaining = null, ?float $ideal = null): array
    {
        return ['date' => $day, 'total' => $total, 'remaining' => $remaining, 'ideal' => $ideal];
    }

    /**
     * @param  list<array{date: string, total: int|null, remaining: int|null, ideal: float|null}>  $days
     * @return array{sprint_id: string, timezone: string, total: int|null, remaining: int|null, days: list<array{date: string, total: int|null, remaining: int|null, ideal: float|null}>}
     */
    private function answer(Sprint $sprint, string $timezone, ?int $total, ?int $remaining, array $days): array
    {
        return ['sprint_id' => $sprint->id, 'timezone' => $timezone, 'total' => $total, 'remaining' => $remaining, 'days' => $days];
    }
}
