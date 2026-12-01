<?php

namespace App\Exception;

use Exception;

class PasswordBadFormatException extends Exception
{
    public function __construct() {
        parent::__construct("Password must contain at least 8 characters, one uppercase letter, one lowercase letter, one number and one special character.", 400);
    }
    
}