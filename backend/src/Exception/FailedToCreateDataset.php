<?php
namespace App\Exception;

use Exception;


class FailedToCreateDataset extends Exception
{
    public function __construct(?string $DOI = null)
    {
        parent::__construct($DOI !== null ? "Failed to create dataset (DOI: $DOI)" : 'Failed to create dataset');
    }
}