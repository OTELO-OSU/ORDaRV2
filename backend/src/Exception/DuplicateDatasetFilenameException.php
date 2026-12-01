<?php

namespace App\Exception;

use Exception;

class DuplicateDatasetFilenameException extends Exception
{
    public function __construct(?string $datasetId = null) {
        $message = "A dataset with this filename already exists!";
        if ($datasetId !== null) {
            $message .= " (Dataset ID: $datasetId)";
        }
        parent::__construct($message, 409);
    }
    
}
