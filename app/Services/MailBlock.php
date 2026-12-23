<?php

namespace App\Services;

/** Something Pharos draws in a mail where its tag stands, with the words for the text part. */
final readonly class MailBlock
{
    public function __construct(public string $html, public string $text) {}
}
