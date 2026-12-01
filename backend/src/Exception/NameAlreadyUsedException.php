<?php

namespace App\Exception;

use Exception;

class NameAlreadyUsedException extends Exception
{

    public function __construct() {
        parent::__construct("This name is already in use.", 409);
    }
    
}