<?php

namespace App\Support;

use Illuminate\Contracts\Support\Htmlable;
use Stringable;

/**
 * The "Label: value" lines of an email, kept as rows so the mail view lays
 * them out as a table (mail::details) and the plain-text part as lines.
 */
final class EmailDetails implements Htmlable, Stringable
{
    /** @param  array<int, array{0: string, 1: string}>  $rows  label and value, as plain text */
    public function __construct(public array $rows = []) {}

    public function add(string $label, string $value): void
    {
        $this->rows[] = [$label, $value];
    }

    public function toHtml(): string
    {
        return implode('<br>', array_map(fn (array $row) => e($row[0]).': '.nl2br(e($row[1]), false), $this->rows));
    }

    public function __toString(): string
    {
        return implode("\n", array_map(fn (array $row) => $row[0].': '.$row[1], $this->rows));
    }
}
