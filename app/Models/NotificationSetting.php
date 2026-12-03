<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Per-notification delivery configuration controlled by admins.
 *
 * Keyed by the notification's fully-qualified class name. Lookups go through
 * {@see self::for()} which caches the full keyed map; the cache is flushed
 * automatically whenever a row is saved or deleted.
 */
class NotificationSetting extends Model
{
    private const CACHE_KEY = 'notification_settings_rows';

    protected $fillable = [
        'key',
        'label',
        'group',
        'description',
        'mail_enabled',
        'database_enabled',
        'is_automatic',
        'custom_subject',
        'custom_body',
        'is_system',
        'sort_order',
        // Recipient control (NotificationRecipientPolicy). RBAC role slugs.
        'include_roles',
        'exclude_roles',
        'include_user_ids',
        'exclude_user_ids',
        'department_ids',
        'apply_to_all',
        'is_mandatory',
    ];

    protected function casts(): array
    {
        return [
            'mail_enabled' => 'boolean',
            'database_enabled' => 'boolean',
            'is_automatic' => 'boolean',
            'is_system' => 'boolean',
            'include_roles' => 'array',
            'exclude_roles' => 'array',
            'include_user_ids' => 'array',
            'exclude_user_ids' => 'array',
            'department_ids' => 'array',
            'apply_to_all' => 'boolean',
            'is_mandatory' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::saved(fn () => self::flushCache());
        static::deleted(fn () => self::flushCache());
    }

    public function roleSettings(): HasMany
    {
        return $this->hasMany(NotificationRoleSetting::class);
    }

    /**
     * The role-level override for $role, if an admin has configured one.
     * Null means: fall back to this event's own settings.
     */
    public function roleSetting(?string $role): ?NotificationRoleSetting
    {
        if ($role === null) {
            return null;
        }

        return $this->roleSettings->firstWhere('role', $role);
    }

    /**
     * Resolve the setting for a notification/mailable key (FQCN), or null when
     * none is configured. Reads from a cached, keyed map to avoid per-send queries.
     */
    public static function for(string $key): ?self
    {
        return self::cachedMap()->get($key);
    }

    /**
     * Cached as plain rows, never as models: the cache refuses to unserialize
     * classes (cache.serializable_classes), so a cached model came back
     * unreadable and every switch on the page was silently ignored.
     *
     * @return Collection<string, self>
     */
    public static function cachedMap(): Collection
    {
        // Fail-open even if the table has not been migrated yet: no settings
        // means notifications send with their defaults (never breaks a send).
        try {
            $rows = Cache::remember(self::CACHE_KEY, now()->addHour(), fn () => self::query()->with('roleSettings')->get()
                ->map(fn (self $s) => [
                    'setting' => $s->getAttributes(),
                    'roles' => $s->roleSettings->map(fn (NotificationRoleSetting $r) => $r->getAttributes())->all(),
                ])->all());

            return collect($rows)
                ->map(fn (array $row) => (new self)->newFromBuilder($row['setting'])->setRelation('roleSettings', NotificationRoleSetting::hydrate($row['roles'])))
                ->keyBy('key');
        } catch (\Throwable) {
            return collect();
        }
    }

    public static function flushCache(): void
    {
        Cache::forget(self::CACHE_KEY);
    }
}
