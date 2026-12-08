<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Pulse\Facades\Pulse;

it('replaces the generated key hash columns from earlier versions', function () {
    if (DB::connection()->getDriverName() !== 'mysql' || version_compare(DB::connection()->getServerVersion(), '9.6', '>=')) {
        $this->markTestSkipped('Requires MySQL older than 9.6, which still supports MD5() in generated columns.');
    }

    Schema::drop('pulse_values');
    Schema::create('pulse_values', function (Blueprint $table) {
        $table->id();
        $table->unsignedInteger('timestamp');
        $table->string('type');
        $table->mediumText('key');
        $table->char('key_hash', 16)->charset('binary')->virtualAs('unhex(md5(`key`))');
        $table->mediumText('value');

        $table->index('timestamp');
        $table->index('type');
        $table->unique(['type', 'key_hash']);
    });
    DB::table('pulse_values')->insert([
        ['timestamp' => now()->timestamp, 'type' => 'system', 'key' => 'server-1', 'value' => 'old'],
        ['timestamp' => now()->timestamp, 'type' => 'system', 'key' => 'server-2', 'value' => 'old'],
    ]);

    expect(Artisan::call('pulse:prepare-mysql-9.6'))->toBe(0);

    $column = collect(Schema::getColumns('pulse_values'))->firstWhere('name', 'key_hash');
    expect($column['generation'])->toBeNull();
    expect(collect(Schema::getIndexes('pulse_values'))->pluck('columns')->all())->toContain(['type', 'key_hash']);

    Pulse::set('system', 'server-1', 'new');
    Pulse::ingest();

    expect(Pulse::ignore(fn () => DB::table('pulse_values')->orderBy('key')->pluck('value', 'key_hash')->all()))->toBe([
        md5('server-1') => 'new',
        md5('server-2') => 'old',
    ]);
});

it('does nothing when the tables are ready', function () {
    Artisan::call('pulse:prepare-mysql-9.6');

    expect(Artisan::output())->toContain(DB::connection()->getDriverName() === 'mysql' ? 'Pulse tables are ready for MySQL 9.6.' : 'Pulse is not using MySQL, so there is nothing to prepare.');
});
