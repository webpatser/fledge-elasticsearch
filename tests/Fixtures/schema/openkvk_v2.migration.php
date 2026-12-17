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

        Schema::createIfNotExists('openkvk_v2_40', function (Blueprint $index) {
            $index->withSetting('number_of_shards', 3);
            $index->withSetting('number_of_replicas', 1);

            $index->boolean('actief');
            $index->keyword('actief');

            $index->keyword('slug');

            $index->double('vestiging');
            $index->keyword('vestiging');
            $index->text('vestiging');

            $index->property('completion', 'vestiging_suggest', [
                'max_input_length' => 50,
                'analyzer' => 'standard',
                'preserve_separators' => false,
                'contexts' => [
                    [
                        'name' => 'actief',
                        'type' => 'category',
                        'path' => 'actief.keyword',
                    ],
                ],
            ]);

            $index->double('dossiernummer');
            $index->keyword('dossiernummer');
            $index->text('dossiernummer');

            $index->property('completion', 'dossiernummer_suggest', [
                'max_input_length' => 50,
                'analyzer' => 'standard',
                'preserve_separators' => false,
                'contexts' => [
                    [
                        'name' => 'actief',
                        'type' => 'category',
                        'path' => 'actief.keyword',
                    ],
                ],
            ]);

            $index->short('subdossiernummer');
            $index->keyword('subdossiernummer');
            $index->text('subdossiernummer');

            $index->keyword('btw');
            $index->keyword('swift');

            $index->keyword('lei');
            $index->property('completion', 'lei_suggest', [
                'max_input_length' => 50,
                'analyzer' => 'standard',
                'preserve_separators' => false,
                'contexts' => [
                    [
                        'name' => 'actief',
                        'type' => 'category',
                        'path' => 'actief.keyword',
                    ],
                ],
            ]);

            $index->double('rsin');
            $index->keyword('rsin');
            $index->text('rsin');

            $index->field('completion', 'rsin_suggest', [
                'max_input_length' => 50,
                'analyzer' => 'standard',
                'preserve_separators' => false,
                'contexts' => [
                    [
                        'name' => 'actief',
                        'type' => 'category',
                        'path' => 'actief.keyword',
                    ],
                ],
            ]);

            $index->text('handelsnaam');
            $index->property('completion', 'handelsnaam_suggest', [
                'max_input_length' => 50,
                'analyzer' => 'standard',
                'preserve_separators' => false,
                'contexts' => [
                    [
                        'name' => 'actief',
                        'type' => 'category',
                        'path' => 'actief.keyword',
                    ],
                ],
            ]);

            $index->keyword('type');
            $index->keyword('subtype');
            $index->text('omschrijving');
            $index->integer('werknemers');
            $index->keyword('sbi');
            $index->text('website');
            $index->text('straat');
            $index->keyword('huisnummer');
            $index->keyword('huisnummertoevoeging');

            $index->text('postcode', hasKeyword: true);
            $index->text('plaats', hasKeyword: true);

            $index->text('bestaandehandelsnaam');
            $index->text('statutairehandelsnaam');
            $index->text('naamsamenwerkingsverband');

            $index->unsignedLong('vbo_id');
            $index->unsignedLong('pand_id');

            $index->geoPoint('locatie');

            $index->boolean('non_mailing_indicatie');

            $index->date('created_at');
            $index->date('updated_at');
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
