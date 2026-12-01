<?php

namespace App\Exception;

use Exception;

class PasswordIsMissingException extends Exception
{
    public function __construct() {
        parent::__construct("Password is required!", 400);
    }
    
}