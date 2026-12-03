<?php

namespace App\Services\Notifications;

use App\Models\NotificationSetting;
use App\Notifications\Concerns\DescribesLeave;
use App\Notifications\Concerns\SendsMailChannel;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Str;

/**
 * The wording of notification emails: the standard template of each event,
 * the one Admin saved for it (Settings → Notifications & Email → Email
 * templates), and the one place a template becomes an email. Real sends, the
 * admin preview, the test email and the employee's preview of their leave
 * email all go through message(), so a preview is what is sent.
 */
class EmailTemplates
{
    /** The longest template Admin may save. */
    public const MAX_BODY = 5000;

    /** Every event: its standard title and text. */
    private const SUBJECT = '{{title}} — {{company_name}}';

    private const BODY = '{{message}}';

    /** Leave events: the text, then every relevant detail on its own line. */
    public const LEAVE_DETAILS = <<<'TEMPLATE'
        Employee: {{employee_details}}
        Department: {{department}}
        Leave type: {{leave_type}}
        Dates: {{leave_dates}}
        Duration: {{duration}}
        Paid or unpaid: {{paid_status}}
        Status: {{status}}
        Decided by: {{decided_by}}
        Remarks: {{remarks}}
        Remaining balance: {{remaining_balance}}
        TEMPLATE;

    /** @var array<string, string> offered to every event */
    public const VARIABLES = [
        'title' => 'The standard heading of this notification',
        'message' => 'The standard text of this notification, worded for whoever receives it',
        'recipient_name' => 'Who the email is addressed to',
    ];

    public function __construct(private readonly TemplateVariableRenderer $renderer) {}

    /** Whether the event's email is written from a template (a payslip or login email has its own fixed design). */
    public static function editable(string $key): bool
    {
        return self::uses($key, SendsMailChannel::class);
    }

    public static function isLeave(string $key): bool
    {
        return self::uses($key, DescribesLeave::class);
    }

    /**
     * The standard template, used until Admin saves another.
     *
     * @return array{subject: string, body: string}
     */
    public function standard(string $key): array
    {
        if (! self::isLeave($key)) {
            return ['subject' => self::SUBJECT, 'body' => self::BODY];
        }

        return [
            'subject' => Str::endsWith($key, '@submitted')
                ? '{{title}}: {{employee_name}}, {{leave_dates}} — {{company_name}}'
                : '{{title}} ({{leave_dates}}) — {{company_name}}',
            'body' => self::BODY."\n\n".self::LEAVE_DETAILS,
        ];
    }

    /**
     * The template in force: the stage's own, else the role's, else the
     * event's, else the standard one — subject and body each on their own.
     *
     * @return array{subject: string, body: string}
     */
    public function inForce(string $key, ?string $role = null): array
    {
        $event = NotificationCatalog::parentKey($key);
        $own = NotificationSetting::for($key);
        $parent = $event !== $key ? NotificationSetting::for($event) : null;
        $standard = $this->standard($key);
        $saved = fn (string $field): ?string => $own?->roleSetting($role)?->{$field} ?: $own?->{$field}
            ?: $parent?->roleSetting($role)?->{$field} ?: $parent?->{$field};

        return [
            'subject' => $saved('custom_subject') ?: $standard['subject'],
            'body' => $saved('custom_body') ?: $standard['body'],
        ];
    }

    /**
     * A template as the email that is sent.
     *
     * @param  array{subject: string, body: string}  $template
     * @param  array<string, mixed>  $variables
     */
    public function message(array $template, array $variables, string $action, string $url): MailMessage
    {
        $subject = trim((string) preg_replace('/\s+/', ' ', $this->renderer->render($template['subject'], $variables)));

        return (new MailMessage)
            ->subject($subject)
            ->greeting('Hello '.($variables['recipient_name'] ?? 'there').',')
            ->lines($this->renderer->body($template['body'], $variables))
            ->action($action, $url)
            ->line('You are receiving this email because you are subscribed to notifications from '.config('app.name').'.');
    }

    private static function uses(string $key, string $trait): bool
    {
        $class = NotificationCatalog::parentKey($key);

        return class_exists($class) && in_array($trait, class_uses_recursive($class), true);
    }
}
