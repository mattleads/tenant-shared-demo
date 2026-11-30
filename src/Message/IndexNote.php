<?php

namespace App\Message;

/** Handled in batches: one UPDATE per flush marks the notes as indexed. */
final readonly class IndexNote
{
    public function __construct(public int $noteId)
    {
    }
}
