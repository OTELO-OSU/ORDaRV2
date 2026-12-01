<?php

namespace App\Exception;

use Exception;

class InvalidFastSignInTokenException extends Exception
{
    public function __construct() {
        parent::__construct("Invalid verification token!", 401);
    }
    
}