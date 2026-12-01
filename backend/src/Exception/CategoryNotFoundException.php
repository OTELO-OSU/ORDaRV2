<?php

namespace App\Exception;

use Exception;

class CategoryNotFoundException extends Exception
{
    public function __construct()
    {
        parent::__construct("Category is not found", 404);
    }
}