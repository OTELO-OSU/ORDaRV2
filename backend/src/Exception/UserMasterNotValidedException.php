<?php

namespace App\Exception;

use Exception;

class UserMasterNotValidedException extends Exception
{
    public $prefix = "info";
    public function __construct() {
        parent::__construct("Your account is pending approval. An email will be sent to you when your request is processed.", 403);
    }
    
}