<?php

declare(strict_types=1);

namespace App\Modules\Attacks\Application\Payload\Request;

use App\Modules\Attacks\Application\Resource\Response\AttackResource;
use Semitexa\Core\Attribute\AsPublicPayload;

#[AsPublicPayload(path: '/attacks/{name}', methods: ['GET'], responseWith: AttackResource::class)]
class AttackPayload
{
    protected string $name = '';

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }
}
