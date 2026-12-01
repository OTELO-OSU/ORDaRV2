<?php

namespace App\Exception;

use Exception;

class ExpiredOrWrongResetPasswordTokenException extends Exception
{
    public function __construct() {
        parent::__construct("Token does not exist or has expired", 401);
    }
    
}