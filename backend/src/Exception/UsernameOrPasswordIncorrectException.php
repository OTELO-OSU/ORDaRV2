<?php

namespace App\Exception;

use Exception;

class UsernameOrPasswordIncorrectException extends Exception
{
    public function __construct() {
        parent::__construct("Username or password is incorrect!", 401);
    }
    
}