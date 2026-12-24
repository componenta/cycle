<?php

declare(strict_types=1);

namespace Componenta\Cycle\Tests;

use Componenta\Cycle\Exception\EntityNotFoundException;

it('reports composite or non-stringable identifiers without losing the original key', function (): void {
    $id = ['article' => 42, 'locale' => 'ru'];
    $error = new EntityNotFoundException('translation', $id);
    expect($error->getMessage())->toBe('Entity [translation] with id [{"article":42,"locale":"ru"}] not found')
        ->and($error->id)->toBe($id);
    $opaque = new \stdClass();
    $error = new EntityNotFoundException('item', $opaque);
    expect($error->getMessage())->toBe('Entity [item] with id [stdClass] not found')
        ->and($error->id)->toBe($opaque);
});
