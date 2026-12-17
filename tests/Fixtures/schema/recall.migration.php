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

        Schema::createIfNotExists('recall_v3_2025_1', function (Blueprint $index) {
            $index->withSetting('number_of_shards', 2);
            $index->withSetting('number_of_replicas', 1);

            // Primary identifier (document _id is set in Sync job)
            $index->keyword('kenteken');
            $index->keyword('kenteken_formatted'); // Formatted with sidecode (e.g., AA-BB-12)

            // Nested: Recall Actions per vehicle
            $index->nested('terugroepacties')->properties(function (Blueprint $nested) {
                // RecallActionStatus fields
                $nested->keyword('referentiecode_rdw');
                $nested->keyword('code_status');
                $nested->text('status'); // Expanded from code via enum

                // RecallAction fields (joined via referentiecode_rdw)
                $nested->date('publicatiedatum_rdw');
                $nested->keyword('meldende_producent_distributeur');
                $nested->keyword('referentiecode_producent');
                $nested->text('omschrijving_defect');
                $nested->keyword('categorie_defect');
                $nested->text('materi_le_gevolgen');
                $nested->text('beschrijving_van_het_herstel');
                $nested->text('meer_informatie_op_internet');
                $nested->keyword('meer_informatie_via_telefoonnummer');
                $nested->text('opmerkingen_rdw');
                $nested->date('datum_aankondiging_producent');
                $nested->date('datum_melding_bij_rdw');
                $nested->keyword('risicobeoordeling_rdw');
                $nested->text('risicobeoordeling_rdw_label'); // Expanded from code via enum
                $nested->date('datum_informeren_eigenaar');
                $nested->date('datum_eigenaren_ge_nformeerd');
                $nested->integer('totaal_aantal_voertuigen_terugroepactie');
                $nested->integer('nationaal_opgegeven_aantal_voertuigen_terugroepactie');
                $nested->date('publicatiedatum_rdw_dt');
                $nested->date('datum_aankondiging_producent_dt');
                $nested->date('datum_melding_bij_rdw_dt');
                $nested->date('datum_informeren_eigenaar_dt');
                $nested->date('datum_eigenaren_ge_nformeerd_dt');

                // Nested: RecallActionRisk (risico's per terugroepactie)
                $nested->nested('risicos')->properties(function (Blueprint $doublyNested) {
                    $doublyNested->keyword('code_risico_gebied');
                    $doublyNested->text('risico_gebied'); // Expanded from code via enum
                });

                // Nested: RecallInformOwner (informeren eigenaar per terugroepactie)
                $nested->nested('informeren')->properties(function (Blueprint $doublyNested) {
                    $doublyNested->keyword('wijze_informeren_eigenaar_code');
                    $doublyNested->text('wijze_informeren_eigenaar'); // Expanded from code via enum
                });

                // Nested: RecallVehicleBrandType (merk/type per terugroepactie)
                $nested->nested('voertuigen')->properties(function (Blueprint $doublyNested) {
                    $doublyNested->keyword('merk');
                    $doublyNested->keyword('handelsbenaming');
                });
            });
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

        Schema::dropIfExists('recall_v3_2025_1');
    }
};
