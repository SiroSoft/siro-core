<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use Siro\Core\Testing\Factory;
use Siro\Core\Testing\Faker;

final class CovLaneDThingFactory extends Factory
{
    protected string $model = CovLaneDThing::class;

    public function definition(): array
    {
        return [
            'name' => Faker::vnFullName(),
            'note' => Faker::sentence(4),
        ];
    }
}
