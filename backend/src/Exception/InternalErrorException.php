<?php

namespace App\Exception;

use Exception;

class InternalErrorException extends Exception
{
    public function __construct() {
        parent::__construct("An internal error occurred!", 500);
    }
    
}
