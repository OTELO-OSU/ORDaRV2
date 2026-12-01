<?php

namespace App\Exception;

use Exception;

class FederationAccountNotExistException extends Exception
{
    private array $data;

    public function __construct($token, $email, ?string $firstname = null, ?string $lastname = null) {
        $missingFields = [];
        if (empty($firstname)) {
            $missingFields[] = "firstname";
        }
        if (empty($lastname)) {
            $missingFields[] = "lastname";
        }
        $this->data = [
            "method" => "FEDE",
            "token" => $token,
            "email" => $email,
            "firstname" => $firstname,
            "lastname" => $lastname,
            "missingFields" => $missingFields
        ];
        parent::__construct("This account is not linked to the application! Would you like to register with this organization?", 401);
    }

    public function getData(): array
    {
        return $this->data;
    }
    
}