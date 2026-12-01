<?php

namespace App\Exception;

use Exception;

class OrcidSubAlreadyAssignedException extends Exception
{

    public function __construct() {
        parent::__construct("This ORCID account is already linked to an account.", 409);
    }
    
}