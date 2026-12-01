<?php

namespace App\Exception;

use Exception;

class InvalidOrExpiredRefreshTokenException extends Exception
{
    public function __construct() {
        parent::__construct("Expired or invalid refresh token!", 498);
    }
    
}