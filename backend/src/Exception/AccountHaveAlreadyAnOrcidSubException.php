<?php

namespace App\Exception;

use Exception;

class AccountHaveAlreadyAnOrcidSubException extends Exception
{

    public function __construct() {
        parent::__construct("This ORDaR account is already linked to another ORCID account.", 409);
    }
    
}