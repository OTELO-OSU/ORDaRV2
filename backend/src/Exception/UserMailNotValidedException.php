<?php

namespace App\Exception;

use Exception;

class UserMailNotValidedException extends Exception
{
    public $prefix = "warning";
    public function __construct() {
        parent::__construct("You must verify your email! A verification email has been sent to you!", 403);
    }
    
}