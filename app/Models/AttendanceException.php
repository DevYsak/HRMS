<?php

namespace App\Models;

use Database\Factories\AttendanceExceptionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A punch exception beside the Face Recognition and ID card (ADMS) punches,
 * which it never changes. See AttendanceExceptionService and
 * ProxyAttendanceDetector.
 *
 *  - missed_punch: an IN / OUT HR or an admin added because the face or ID
 *    card punch was missed. It owns one punch (source "exception").
 *  - suspected_proxy: a punch that looks like someone else's, for review.
 */
#[Fillable(['employee_id', 'work_date', 'kind', 'direction', 'punched_at', 'method', 'signal', 'related_employee_id',
    'attendance_punch_id', 'evidence', 'reason', 'status', 'created_by', 'reviewed_by', 'reviewed_at', 'review_note', 'dedupe_key'])]
class AttendanceException extends Model
{
    /** @use HasFactory<AttendanceExceptionFactory> */
    use HasFactory;

    public const KIND_MISSED_PUNCH = 'missed_punch';

    public const KIND_SUSPECTED_PROXY = 'suspected_proxy';

    /** The punch source an exception writes. Device sync never writes it. */
    public const PUNCH_SOURCE = 'exception';

    public const STATUS_APPLIED = 'applied';

    public const STATUS_REVERTED = 'reverted';

    public const STATUS_OPEN = 'open';

    public const STATUS_CONFIRMED = 'confirmed';

    public const STATUS_DISMISSED = 'dismissed';

    /** The punch methods an exception stands in for. */
    public const METHODS = ['face' => 'Face recognition', 'id_card' => 'ID card'];

    /** Proxy signals, with how they read. */
    public const SIGNALS = [
        'card_without_face' => 'ID card used, no face recognition all day',
        'punch_on_leave' => 'Punched on an approved leave day',
        'outside_employment' => 'Punched outside employment dates',
        'two_devices' => 'Two devices within minutes',
        'cards_together' => 'ID cards repeatedly tapped together',
    ];

    protected function casts(): array
    {
        return [
            'work_date' => 'date',
            'punched_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'evidence' => 'array',
        ];
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** @return BelongsTo<Employee, $this> */
    public function relatedEmployee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'related_employee_id');
    }

    /** @return BelongsTo<AttendancePunch, $this> */
    public function punch(): BelongsTo
    {
        return $this->belongsTo(AttendancePunch::class, 'attendance_punch_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function scopeMissedPunches(Builder $query): void
    {
        $query->where('kind', self::KIND_MISSED_PUNCH);
    }

    public function scopeSuspectedProxy(Builder $query): void
    {
        $query->where('kind', self::KIND_SUSPECTED_PROXY);
    }

    public function methodLabel(): string
    {
        return self::METHODS[$this->method] ?? ucfirst(str_replace('_', ' ', (string) $this->method));
    }

    public function signalLabel(): string
    {
        return self::SIGNALS[$this->signal] ?? ucfirst(str_replace('_', ' ', (string) $this->signal));
    }
}
