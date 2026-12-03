<?php

namespace App\Services\Notifications;

use App\Support\EmailDetails;

/**
 * Renders {{variable}} tokens in an admin-edited subject/body against a
 * concrete data set, and validates a template against the variables an event
 * actually offers before it can be saved.
 *
 * A template is data entered by an admin, not code — an unknown variable
 * must be rejected at save time rather than left to render as literal
 * "{{typo}}" text in a real email.
 */
class TemplateVariableRenderer
{
    private const TOKEN = '/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/';

    /** "Label: {{variable}}" — a label of plain words, then a line carrying a variable. */
    private const DETAIL_LINE = '/^\**([^:{}*]{1,40}?)\**\s*:\s*\**\s*(.*\{\{\s*[a-zA-Z0-9_]+\s*\}\}.*)$/u';

    public function render(string $template, array $variables): string
    {
        return preg_replace_callback(
            self::TOKEN,
            fn (array $m) => array_key_exists($m[1], $variables) ? (string) $variables[$m[1]] : $m[0],
            $template,
        );
    }

    /**
     * An email body as mail lines. Each line of the template is its own
     * paragraph; consecutive "Label: {{variable}}" lines become one table of
     * details. A line whose variables are all empty is left out — "Remarks"
     * on a request nobody has decided yet, say.
     *
     * @param  array<string, mixed>  $variables
     * @return array<int, string|EmailDetails>
     */
    public function body(string $template, array $variables): array
    {
        $blocks = [];

        foreach (preg_split('/\r\n|\r|\n/', $template) as $line) {
            $line = trim($line);

            if ($line === '' || $this->isEmptyLine($line, $variables)) {
                continue;
            }

            if (preg_match(self::DETAIL_LINE, $line, $m) !== 1) {
                $blocks[] = $this->render($line, $variables);

                continue;
            }

            $last = end($blocks);
            if (! $last instanceof EmailDetails) {
                $blocks[] = $last = new EmailDetails;
            }
            $last->add(trim($m[1]), trim($this->render($m[2], $variables)));
        }

        return $blocks;
    }

    /**
     * @param  array<int, string>  $allowed
     * @return array<int, string> the unknown variable names referenced, if any
     */
    public function unknownVariables(string $template, array $allowed): array
    {
        preg_match_all(self::TOKEN, $template, $matches);

        return array_values(array_unique(array_diff($matches[1], $allowed)));
    }

    /**
     * The line has variables, and every one of them is known and empty.
     *
     * @param  array<string, mixed>  $variables
     */
    private function isEmptyLine(string $line, array $variables): bool
    {
        preg_match_all(self::TOKEN, $line, $matches);

        return $matches[1] !== [] && collect($matches[1])
            ->every(fn (string $name) => array_key_exists($name, $variables) && trim((string) $variables[$name]) === '');
    }
}
