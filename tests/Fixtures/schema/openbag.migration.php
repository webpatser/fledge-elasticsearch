<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Fledge\Elasticsearch\Schema\Blueprint;
use Fledge\Elasticsearch\Schema\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (app()->environment('testing')) {
            return;
        }

        Schema::createIfNotExists('openbag_v2_50', function (Blueprint $index) {
            $index->withSetting('number_of_shards', 3);
            $index->withSetting('number_of_replicas', 1);

            $index->keyword('slug');
            $index->keyword('openbareruimte');
            $index->keyword('huisnummer');
            $index->keyword('huisletter');
            $index->keyword('huisnummertoevoeging');
            $index->keyword('postcode');
            $index->keyword('woonplaats');
            $index->keyword('gemeente');
            $index->keyword('provincie');
            $index->keyword('nevenadres');
            $index->keyword('verblijfsobjectgebruiksdoel');
            $index->keyword('verblijfsobjectstatus');
            $index->keyword('pandstatus');
            $index->keyword('object_type');
            $index->integer('oppervlakteverblijfsobject');
            $index->integer('pandbouwjaar');
            $index->float('x');
            $index->float('y');
            $index->unsignedLong('object_id');
            $index->unsignedLong('pand_id');
            $index->geo('locatie');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (app()->environment('testing')) {
            return;
        }

        //
    }
};
