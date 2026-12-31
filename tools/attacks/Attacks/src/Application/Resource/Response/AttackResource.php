<?php

declare(strict_types=1);

namespace App\Modules\Attacks\Application\Resource\Response;

use Semitexa\Core\Attribute\AsResource;
use Semitexa\Core\Contract\ResourceInterface;
use Semitexa\Core\Http\Response\ResourceResponse;

#[AsResource(handle: 'attacks')]
class AttackResource extends ResourceResponse implements ResourceInterface
{
}
