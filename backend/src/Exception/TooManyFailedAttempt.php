<?php

namespace App\Exception;

use Exception;

class TooManyFailedAttempt extends Exception
{
    public function __construct() {
        parent::__construct("Too many failed login attempts!", 429);
    }
    
}