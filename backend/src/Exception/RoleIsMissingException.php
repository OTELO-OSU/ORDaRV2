<?php

namespace App\Exception;

use Exception;

class RoleIsMissingException extends Exception
{
    public function __construct() {
        parent::__construct("Role is required!", 400);
    }
    
}