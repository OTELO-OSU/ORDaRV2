<?php

namespace App\Exception;

use Exception;

class PassAndPassConfirmAreNotTheSameException extends Exception
{
    public function __construct() {
        parent::__construct("Password confirmation and password do not match!", 400);
    }
    
}