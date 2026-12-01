<?php

namespace App\Exception;

use Exception;

class InvalidOrcidCodeException extends Exception
{
    public function __construct() {
        parent::__construct("Invalid ORCID code!", 401);
    }
    
}