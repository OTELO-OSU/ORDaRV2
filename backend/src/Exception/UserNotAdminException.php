<?php

namespace App\Exception;

use Exception;

class UserNotAdminException extends Exception
{
    public function __construct() {
        parent::__construct("User is not an admin!", 403);
    }
    
}