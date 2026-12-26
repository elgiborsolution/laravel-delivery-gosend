<?php

use ESolution\GoSend\Models\GoSendDelivery;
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

it('keeps the table and rows when a later published copy is rolled back', function () {
    // auto-loaded package migration already ran (TestCase); publish a copy as the app would
    $dir = sys_get_temp_dir() . '/gosend-published-' . uniqid();
    mkdir($dir);
    copy(
        glob(__DIR__ . '/../../database/migrations/*_create_gosend_deliveries_table.php')[0],
        $dir . '/2030_01_01_000000_create_gosend_deliveries_table.php'
    );
    GoSendDelivery::create(['order_no' => 'GK-1', 'store_order_id' => 'S1']);

    $this->artisan('migrate', ['--path' => $dir, '--realpath' => true])->assertSuccessful();
    $this->artisan('migrate:rollback', ['--path' => $dir, '--realpath' => true])->assertSuccessful();

    expect(Schema::hasTable('gosend_deliveries'))->toBeTrue()
        ->and(GoSendDelivery::where('order_no', 'GK-1')->exists())->toBeTrue();

    // the last recorded copy still owns the table
    $this->artisan('migrate:rollback')->assertSuccessful();
    expect(Schema::hasTable('gosend_deliveries'))->toBeFalse();

    unlink($dir . '/2030_01_01_000000_create_gosend_deliveries_table.php');
    rmdir($dir);
});
