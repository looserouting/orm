<?php

namespace Orm\Tests\Integration\Fixtures\Entity;

use Orm\Attribute\Id;
use Orm\Entity\BaseEntity;

class IntegrationPostEntity extends BaseEntity
{
    #[Id]
    private int $id = 0;

    private string $title = '';

    private string $body = '';

    public function getId(): int
    {
        return $this->id;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getBody(): string
    {
        return $this->body;
    }
}
