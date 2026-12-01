<?php

namespace App\Exception;

use Exception;

class BadRequestException extends Exception
{

    public function __construct() {
        parent::__construct("Invalid request body", 400);
    }
    
}