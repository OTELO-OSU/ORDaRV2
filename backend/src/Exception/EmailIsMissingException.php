<?php

namespace App\Exception;

use Exception;

class EmailIsMissingException extends Exception
{
    public function __construct() {
        parent::__construct("Email is required!", 400);
    }
    
}