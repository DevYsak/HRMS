<?php

namespace App\Services\Attendance;

use App\Models\AttendanceException;
use App\Models\AttendancePunch;
use App\Models\Employee;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Finds attendance that may have been punched by someone else — another
 * employee using a colleague's ID card, or a face that is not theirs — from
 * the device punches only (Face Recognition, fingerprint and ID card through
 * the biometric engine / ADMS). Read-only for attendance: each finding is a
 * suspected-proxy flag (AttendanceException) for HR to confirm or dismiss.
 *
 * Signals:
 *  - card_without_face  an ID card used on a past day with no face (or
 *                       fingerprint) punch all day: the card came in, the
 *                       person never showed their face;
 *  - punch_on_leave     a device punch on a full day of approved leave;
 *  - outside_employment a device punch before joining or after the last
 *                       working day (a card or face still enrolled);
 *  - two_devices        punches on two different devices within
 *                       TWO_DEVICES_SECONDS;
 *  - cards_together     two employees' ID cards read on the same device within
 *                       CARDS_TOGETHER_SECONDS of each other on at least
 *                       CARDS_TOGETHER_DAYS days in CARDS_TOGETHER_LOOKBACK_DAYS —
 *                       one person tapping two cards, as a pattern.
 *
 * Each finding is created once (dedupe key); a dismissed one is not raised
 * again.
 */
class ProxyAttendanceDetector
{
    /** Punches the system or a person wrote — not device reads. */
    public const NON_DEVICE_SOURCES = ['regularisation', 'exception', 'system_auto', 'web', 'mobile', 'manual'];

    public const FACE_METHODS = ['face', 'fingerprint'];

    public const CARD_METHODS = ['id_card', 'physical_card'];

    public const TWO_DEVICES_SECONDS = 180;

    public const CARDS_TOGETHER_SECONDS = 15;

    public const CARDS_TOGETHER_DAYS = 3;

    public const CARDS_TOGETHER_LOOKBACK_DAYS = 14;

    public function __construct(private readonly WorkingDayResolver $days) {}

    /**
     * Scan $from to $to (never past today) and raise new flags.
     *
     * @return array{found: int, created: int, by_signal: array<string, int>}
     */
    public function scan(CarbonInterface $from, CarbonInterface $to): array
    {
        $start = Carbon::parse($from->toDateString());
        $end = Carbon::parse($to->toDateString())->min(Carbon::today());
        $result = ['found' => 0, 'created' => 0, 'by_signal' => array_fill_keys(array_keys(AttendanceException::SIGNALS), 0)];
        if ($start->gt($end)) {
            return $result;
        }

        $lookbackStart = $start->copy()->min($end->copy()->subDays(self::CARDS_TOGETHER_LOOKBACK_DAYS - 1));
        $punches = AttendancePunch::query()
            ->whereBetween('punch_date', [$lookbackStart->toDateString(), $end->toDateString()])
            ->where(fn ($q) => $q->whereNull('source')->orWhereNotIn('source', self::NON_DEVICE_SOURCES))
            ->whereNull('excluded_at')   // explained and set aside by HR
            ->orderBy('punched_at')
            ->get(['id', 'employee_id', 'punched_at', 'punch_date', 'method', 'device_serial', 'source']);
        if ($punches->isEmpty()) {
            return $result;
        }

        $inRange = $punches->filter(fn (AttendancePunch $p) => $p->punch_date->betweenIncluded($start, $end));
        $employees = Employee::with('user')->whereIn('id', $punches->pluck('employee_id')->unique())->get()->keyBy('id');

        $findings = [
            ...$this->perEmployeeDay($inRange, $employees, $start, $end),
            ...$this->cardsTogether($punches, $start, $end),
        ];

        foreach ($findings as $finding) {
            $result['found']++;
            $flag = AttendanceException::firstOrCreate(['dedupe_key' => $finding['dedupe_key']], $finding + [
                'kind' => AttendanceException::KIND_SUSPECTED_PROXY,
                'status' => AttendanceException::STATUS_OPEN,
            ]);
            if ($flag->wasRecentlyCreated) {
                $result['created']++;
                $result['by_signal'][$finding['signal']]++;
            }
        }

        return $result;
    }

    /**
     * card_without_face, punch_on_leave, outside_employment and two_devices,
     * one employee-day at a time.
     *
     * @param  Collection<int, AttendancePunch>  $punches
     * @param  Collection<int, Employee>  $employees
     * @return list<array<string, mixed>>
     */
    private function perEmployeeDay(Collection $punches, Collection $employees, Carbon $start, Carbon $end): array
    {
        $findings = [];
        $today = Carbon::today()->toDateString();

        foreach ($punches->groupBy('employee_id') as $employeeId => $mine) {
            $employee = $employees->get($employeeId);
            if ($employee === null) {
                continue;
            }
            $states = $this->days->classifyRange($employee, $start, $end);

            foreach ($mine->groupBy(fn (AttendancePunch $p) => $p->punch_date->toDateString()) as $date => $day) {
                $day = $day->sortBy('punched_at')->values();
                $methods = $day->pluck('method')->filter()->unique();
                $base = ['employee_id' => $employeeId, 'work_date' => $date];
                $state = $states[$date] ?? null;

                if ($date < $today && $methods->intersect(self::CARD_METHODS)->isNotEmpty() && $methods->intersect(self::FACE_METHODS)->isEmpty()) {
                    $card = $day->first(fn (AttendancePunch $p) => in_array($p->method, self::CARD_METHODS, true));
                    $findings[] = $base + $this->suspect($card) + ['signal' => 'card_without_face',
                        'dedupe_key' => "card_without_face:{$employeeId}:{$date}",
                        'evidence' => ['punches' => $this->describe($day), 'note' => 'ID card read '.$day->count().'× with no face recognition all day']];
                }

                if (($state['state'] ?? null) === WorkingDayResolver::APPROVED_LEAVE && ($state['leave_days'] ?? 0) >= 1) {
                    $findings[] = $base + $this->suspect($day->first()) + ['signal' => 'punch_on_leave',
                        'dedupe_key' => "punch_on_leave:{$employeeId}:{$date}",
                        'evidence' => ['punches' => $this->describe($day), 'note' => 'A full day of approved leave']];
                }

                if (in_array($state['state'] ?? null, [WorkingDayResolver::EMPLOYMENT_NOT_STARTED, WorkingDayResolver::EMPLOYMENT_ENDED], true)) {
                    $findings[] = $base + $this->suspect($day->first()) + ['signal' => 'outside_employment',
                        'dedupe_key' => "outside_employment:{$employeeId}:{$date}",
                        'evidence' => ['punches' => $this->describe($day),
                            'note' => $state['state'] === WorkingDayResolver::EMPLOYMENT_ENDED ? 'After the last working day' : 'Before the joining date']];
                }

                for ($i = 1; $i < $day->count(); $i++) {
                    [$a, $b] = [$day[$i - 1], $day[$i]];
                    if ($a->device_serial && $b->device_serial && $a->device_serial !== $b->device_serial
                        && $a->punched_at->diffInSeconds($b->punched_at, true) <= self::TWO_DEVICES_SECONDS) {
                        $findings[] = $base + $this->suspect($b) + ['signal' => 'two_devices',
                            'dedupe_key' => "two_devices:{$employeeId}:{$date}",
                            'evidence' => ['punches' => $this->describe(collect([$a, $b])),
                                'note' => 'Read on '.$a->device_serial.' and '.$b->device_serial.' '.(int) $a->punched_at->diffInSeconds($b->punched_at, true).' seconds apart']];
                        break;
                    }
                }
            }
        }

        return $findings;
    }

    /**
     * cards_together: two employees' ID cards read back to back on the same
     * device, as a pattern over the lookback window; flagged on each such day
     * inside the scan range, for both employees.
     *
     * @param  Collection<int, AttendancePunch>  $punches
     * @return list<array<string, mixed>>
     */
    private function cardsTogether(Collection $punches, Carbon $start, Carbon $end): array
    {
        $occurrences = [];   // pair key => list of [date, a, b]
        $cards = $punches->filter(fn (AttendancePunch $p) => in_array($p->method, self::CARD_METHODS, true) && $p->device_serial);

        foreach ($cards->groupBy('device_serial') as $onDevice) {
            $onDevice = $onDevice->sortBy('punched_at')->values();
            for ($i = 1; $i < $onDevice->count(); $i++) {
                [$a, $b] = [$onDevice[$i - 1], $onDevice[$i]];
                if ($a->employee_id === $b->employee_id || $a->punched_at->diffInSeconds($b->punched_at, true) > self::CARDS_TOGETHER_SECONDS) {
                    continue;
                }
                $pair = min($a->employee_id, $b->employee_id).'-'.max($a->employee_id, $b->employee_id);
                $occurrences[$pair][] = [$a->punch_date->toDateString(), $a, $b];
            }
        }

        $findings = [];
        foreach ($occurrences as $list) {
            $dates = array_values(array_unique(array_column($list, 0)));
            if (count($dates) < self::CARDS_TOGETHER_DAYS) {
                continue;
            }
            sort($dates);
            foreach ($list as [$date, $a, $b]) {
                if ($date < $start->toDateString() || $date > $end->toDateString()) {
                    continue;
                }
                foreach ([[$a, $b], [$b, $a]] as [$mine, $theirs]) {
                    $findings[] = ['employee_id' => $mine->employee_id, 'work_date' => $date, 'related_employee_id' => $theirs->employee_id,
                        'signal' => 'cards_together',
                        'dedupe_key' => "cards_together:{$mine->employee_id}:{$date}:{$theirs->employee_id}",
                        'evidence' => ['punches' => $this->describe(collect([$a, $b])->sortBy('punched_at')),
                            'days' => $dates, 'note' => 'Read '.(int) $a->punched_at->diffInSeconds($b->punched_at, true).' seconds apart on '.$a->device_serial
                                .' — together on '.count($dates).' days in '.self::CARDS_TOGETHER_LOOKBACK_DAYS]] + $this->suspect($mine);
                }
            }
        }

        // One flag per employee, day and partner (the same pair may tap together twice a day).
        return array_values(collect($findings)->keyBy('dedupe_key')->all());
    }

    /** @return array{attendance_punch_id: ?int, punched_at: mixed, method: ?string} */
    private function suspect(?AttendancePunch $punch): array
    {
        return ['attendance_punch_id' => $punch?->id, 'punched_at' => $punch?->punched_at, 'method' => $punch?->method];
    }

    /**
     * @param  Collection<int, AttendancePunch>  $punches
     * @return list<array{time: string, method: string, device: ?string, employee_id: int}>
     */
    private function describe(Collection $punches): array
    {
        return $punches->map(fn (AttendancePunch $p) => [
            'time' => $p->punched_at->toImmutable()->userTime(),
            'method' => $p->methodEnum()?->label() ?? ucfirst((string) $p->method),
            'device' => $p->device_serial,
            'employee_id' => $p->employee_id,
        ])->values()->all();
    }
}
