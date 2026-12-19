<?php

namespace Orm\Tests\Integration\Fixtures\Entity;

use Orm\Attribute\Column;
use Orm\Attribute\Id;
use Orm\Entity\BaseEntity;

class IntegrationUserEntity extends BaseEntity
{
    #[Id]
    private int $id = 0;

    #[Column(unique: true)]
    private string $username = '';

    #[Column(name: 'email_address')]
    private string $email = '';

    private bool $active = true;

    private ?string $nickname = null;

    public function getId(): int
    {
        return $this->id;
    }

    public function getUsername(): string
    {
        return $this->username;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function getNickname(): ?string
    {
        return $this->nickname;
    }
}
