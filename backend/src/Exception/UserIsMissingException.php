<?php

namespace App\Exception;

use Exception;

class UserIsMissingException extends Exception
{
    public function __construct()
    {
        parent::__construct("User is required!", 400);
    }
}