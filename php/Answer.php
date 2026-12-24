<?php

declare(strict_types=1);

namespace Alerts;

/** What came back. The note is a word; every language has a sentence for it. */
final readonly class Answer
{
    /** @param bool $final trying again would not help @param int $wait seconds the other side asked for */
    public function __construct(public bool $good, public ?string $note = null, public ?int $code = null, public bool $final = false, public int $wait = 0, public ?string $remote = null) {}
}
