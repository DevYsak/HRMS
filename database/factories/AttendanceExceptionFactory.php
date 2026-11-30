<?php

namespace Database\Factories;

use App\Models\AttendanceException;
use App\Models\Employee;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AttendanceException>
 */
class AttendanceExceptionFactory extends Factory
{
    /**
     * A suspected-proxy flag waiting for review.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $date = fake()->dateTimeBetween('-10 days', '-1 day')->format('Y-m-d');

        return [
            'employee_id' => Employee::factory(),
            'work_date' => $date,
            'kind' => AttendanceException::KIND_SUSPECTED_PROXY,
            'signal' => 'card_without_face',
            'method' => 'id_card',
            'punched_at' => $date.' 19:00:00',
            'evidence' => ['punches' => [['time' => '07:00 PM', 'method' => 'ID card', 'device' => 'DEV1']]],
            'status' => AttendanceException::STATUS_OPEN,
        ];
    }

    /** An IN / OUT exception HR applied. */
    public function missedPunch(string $direction = 'in'): static
    {
        return $this->state(fn (array $attributes) => [
            'kind' => AttendanceException::KIND_MISSED_PUNCH,
            'signal' => null,
            'direction' => $direction,
            'method' => $direction === 'in' ? 'face' : 'id_card',
            'punched_at' => $attributes['work_date'].($direction === 'in' ? ' 10:30:00' : ' 19:30:00'),
            'reason' => 'Face device did not read the employee',
            'evidence' => null,
            'status' => AttendanceException::STATUS_APPLIED,
        ]);
    }
}
