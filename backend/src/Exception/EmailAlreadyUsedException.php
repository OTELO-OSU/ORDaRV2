<?php

namespace App\Exception;

use Exception;

class EmailAlreadyUsedException extends Exception
{
    public function __construct() {
        parent::__construct("Email is already in use!", 409);
    }
    
}