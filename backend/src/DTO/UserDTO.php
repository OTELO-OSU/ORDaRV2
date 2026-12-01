<?php

namespace App\DTO;

class UserDTO
{
    public int $id;
    public string $email;
    public array $roles;
    public bool $mailValidation;
    public string $name;
    public string $firstname;
    public bool $areOrcidLinked;
    public ?string $orcid_sub;
    public ?string $institution;
    public ?array $research_field;
    public ?string $requestedRole;
    public ?array $subscription;
    public ?string $createdAt;
    public ?string $updatedAt;
    public function __construct(int $id, string $email, array $roles, bool $mailValidation, string $name, string $firstname, bool $areOrcidLinked, ?string $orcid_sub, ?string $institution, ?array $research_field, ?string $requestedRole, ?array $subscription, ?string $createdAt, ?string $updatedAt)
    {
        $this->id = $id;
        $this->email = $email;
        $this->roles = $roles;
        $this->mailValidation = $mailValidation;
        $this->name = $name;
        $this->firstname = $firstname;
        $this->areOrcidLinked = $areOrcidLinked;
        $this->orcid_sub = $orcid_sub;
        $this->institution = $institution;
        $this->research_field = $research_field;
        $this->subscription = $subscription;
        $this->requestedRole = $requestedRole;
        $this->createdAt = $createdAt;
        $this->updatedAt = $updatedAt;
    }
}