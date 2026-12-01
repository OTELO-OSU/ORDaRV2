<?php

namespace App\Exception;

use Exception;

class EmailAlreadyUsedConfirmationMailHasBeenSentException extends Exception
{

    public function __construct() {
        parent::__construct("Account already exists, a verification email has been sent.", 409);
    }
    
}