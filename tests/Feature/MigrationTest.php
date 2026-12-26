<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

// Apps may publish a copy while the package also auto-loads its own; named classes would collide.
it('ships every migration as an anonymous class that can be loaded twice and rerun', function (string $file) {
    $first = require $file;
    $second = require $file;

    expect($first)->toBeInstanceOf(Migration::class)
        ->and($second)->toBeInstanceOf(Migration::class);

    expect(Schema::hasTable('gosend_deliveries'))->toBeTrue();
    $second->up(); // table already created by the auto-loaded copy: must be a no-op
    expect(Schema::hasTable('gosend_deliveries'))->toBeTrue();
})->with(fn () => glob(__DIR__ . '/../../database/migrations/*.php'));
