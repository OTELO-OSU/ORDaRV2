<?php

namespace App\Exception;

use Exception;

class ExpiredMailTokenException extends Exception
{
    public function __construct() {
        parent::__construct("The token has expired! A verification email has been sent to you.", 401);
    }
    
}
