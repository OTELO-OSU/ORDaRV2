<?php

namespace App\Exception;

use Exception;

class EmailBadFormatException extends Exception
{
    public function __construct() {
        parent::__construct("Email is badly formatted", 400);
    }
    
}