<?php

namespace App\Exception;

use Exception;

class NameIsMissingException extends Exception
{
    public function __construct() {
        parent::__construct("Name is required!", 400);
    }
    
}