<?php

namespace App\Exception;

use Exception;

class WrongTokenException extends Exception
{
    public function __construct() {
        parent::__construct("Incorrect token", 401);
    }
    
}