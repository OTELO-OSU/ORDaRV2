<?php

namespace App\Message;

/** Implemented by jobs that concern a dataset. */
interface NotifiableJob
{
    public function getDatasetDoi(): string;

    public function shouldNotifyAuthor(): bool;
}
