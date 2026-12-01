<?php

namespace App\Exception;

use Exception;

class DataFieldTooLongException extends Exception
{
    public function __construct($field) {
        parent::__construct("The value of the field '$field' is too long!", 400);
    }
    
}