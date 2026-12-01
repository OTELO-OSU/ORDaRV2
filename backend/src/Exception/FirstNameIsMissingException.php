<?php

namespace App\Exception;

use Exception;

class FirstNameIsMissingException extends Exception
{
    public function __construct() {
        parent::__construct("First name is required!", 400);
    }
    
}