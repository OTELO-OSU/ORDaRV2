<?php

namespace App\DTO;

use Symfony\Component\HttpFoundation\Cookie;

class PairTokenCookieDTO {

    public function __construct(
        public string $token,
        public Cookie $cookie,
        public UserDTO $user,
    ){}
}