<?php

namespace App\Exception;

use Exception;

class OrcidSubNotFoundException extends Exception
{
    private array $data;

    public function __construct($token, $email, ?string $firstname = null, ?string $lastname = null, ?string $orcidSub = null) {
        $missingFields = [];
        if (empty($firstname)) {
            $missingFields[] = "firstname";
        }
        if (empty($lastname)) {
            $missingFields[] = "lastname";
        }
        $this->data = [
            "method" => "ORCID",
            "token" => $token,
            "email" => $email,
            "firstname" => $firstname,
            "lastname" => $lastname,
            "orcidSub" => $orcidSub,  // ADD THIS
            "missingFields" => $missingFields
        ];
        parent::__construct("This ORCID account is not linked to any account!", 404);
    }

        public function getData(): array
    {
        return $this->data;
    }
}